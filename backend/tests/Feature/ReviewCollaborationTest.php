<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ClientReviewMail;
use App\Models\Client;
use App\Models\User;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/** Review comments, version restore and "Send to client". */
class ReviewCollaborationTest extends ApiTestCase
{
    private Client $client;

    private User $lead;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->makeClient('acme', ['US', 'UK']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client], attrs: ['name' => 'Lena Lead']);
        $this->viewer = $this->makeUser(Role::ClientViewer, [$this->client], attrs: ['name' => 'Cleo Client', 'email' => 'cleo@client.test']);
    }

    public function test_comments_replies_and_resolving_persist(): void
    {
        $q = $this->q('acme');
        $thread = $this->as($this->viewer)->postJson('/api/reviews/weekly/US/comments'.$q, ['body' => '  Why did TACoS rise?  '])
            ->assertCreated()->assertJsonPath('author', 'Cleo Client')->assertJsonPath('body', 'Why did TACoS rise?')->assertJsonPath('resolved', false);
        $id = $thread->json('id');

        $this->as($this->lead)->postJson('/api/reviews/weekly/US/comments'.$q, ['body' => 'Launch spend; easing next week.', 'parentId' => $id])
            ->assertCreated()->assertJsonPath('id', $id)->assertJsonPath('replies.0.author', 'Lena Lead');
        $this->as($this->viewer)->patchJson("/api/reviews/weekly/US/comments/$id".$q, ['resolved' => true])->assertForbidden();
        $this->as($this->lead)->patchJson("/api/reviews/weekly/US/comments/$id".$q, ['resolved' => true])->assertOk()->assertJsonPath('resolved', true);

        $section = collect($this->as($this->lead)->getJson('/api/reviews/weekly'.$q)->json('sections'))->firstWhere('marketplace', 'US');
        $this->assertCount(1, $section['comments']);
        $this->assertTrue($section['comments'][0]['resolved']);
        $this->assertCount(1, $section['comments'][0]['replies']);

        // A comment id from another section is not found there; empty comments are rejected
        $this->as($this->lead)->patchJson("/api/reviews/weekly/UK/comments/$id".$q, ['resolved' => false])->assertNotFound();
        $this->as($this->lead)->postJson('/api/reviews/weekly/UK/comments'.$q, ['body' => 'x', 'parentId' => $id])->assertNotFound();
        $this->as($this->lead)->postJson('/api/reviews/weekly/US/comments'.$q, ['body' => '   '])->assertStatus(422);
        $this->as($this->lead)->postJson('/api/reviews/weekly/AU/comments'.$q, ['body' => 'x'])->assertNotFound();
    }

    public function test_comments_are_tenant_scoped(): void
    {
        $other = $this->makeClient('other', ['US']);
        $outsider = $this->makeUser(Role::TeamLead, [$other]);
        $this->as($outsider)->postJson('/api/reviews/weekly/US/comments'.$this->q('acme'), ['body' => 'hi'])->assertForbidden();
        $id = $this->as($this->lead)->postJson('/api/reviews/weekly/US/comments'.$this->q('acme'), ['body' => 'hi'])->json('id');
        $this->as($outsider)->patchJson("/api/reviews/weekly/US/comments/$id".$this->q('other'), ['resolved' => true])->assertNotFound();
    }

    public function test_restoring_a_version_brings_its_narrative_back(): void
    {
        $q = $this->q('acme');
        $this->as($this->lead)->patchJson('/api/reviews/weekly/US'.$q, ['narrativeHtml' => '<p>First</p>'])->assertOk();
        $this->as($this->lead)->patchJson('/api/reviews/weekly/US'.$q, ['narrativeHtml' => '<p>Second</p>'])->assertOk();
        $first = collect($this->as($this->lead)->getJson('/api/reviews/weekly'.$q)->json('versions'))->firstWhere('label', 'v1');

        $this->as($this->viewer)->postJson("/api/reviews/weekly/versions/{$first['id']}/restore".$q)->assertForbidden();
        $this->as($this->lead)->postJson("/api/reviews/weekly/versions/{$first['id']}/restore".$q)
            ->assertOk()->assertJsonPath('narrativeHtml', '<p>First</p>');
        $versions = $this->as($this->lead)->getJson('/api/reviews/weekly'.$q)->json('versions');
        $this->assertSame('Restored v1', $versions[0]['summary']);
        $this->assertSame('v3', $versions[0]['label']);

        // Approved sections stay locked
        $this->as($this->lead)->patchJson('/api/reviews/weekly/US'.$q, ['status' => 'approved'])->assertOk();
        $this->as($this->lead)->postJson("/api/reviews/weekly/versions/{$first['id']}/restore".$q)->assertStatus(409);
        $this->as($this->lead)->postJson('/api/reviews/weekly/versions/999999/restore'.$q)->assertNotFound();
    }

    public function test_send_goes_only_to_people_with_access_to_the_client(): void
    {
        Event::fake([MessageSent::class]);
        $q = $this->q('acme');
        $this->as($this->lead)->postJson('/api/reviews/weekly/send'.$q, ['recipients' => ['someone@else.test'], 'subject' => 'Review'])
            ->assertStatus(422)->assertJsonValidationErrors(['recipients']);
        $this->as($this->viewer)->postJson('/api/reviews/weekly/send'.$q, ['recipients' => ['cleo@client.test'], 'subject' => 'Review'])->assertForbidden();

        $res = $this->as($this->lead)->postJson('/api/reviews/weekly/send'.$q, ['recipients' => ['Cleo@Client.test'], 'subject' => 'Weekly review', 'message' => 'Hi'])->assertOk();
        $res->assertJsonPath('sentTo', ['cleo@client.test'])->assertJsonPath('notApproved', ['US', 'UK']);
        Event::assertDispatched(MessageSent::class, 1);
        $this->as($this->lead)->getJson('/api/reviews/weekly'.$q)->assertJsonPath('recipients', ['cleo@client.test']);
    }

    public function test_sent_review_uses_the_branded_template_and_replies_go_to_the_sender(): void
    {
        Mail::fake();
        $this->as($this->lead)->postJson('/api/reviews/weekly/send'.$this->q('acme'), [
            'recipients' => ['cleo@client.test'], 'subject' => 'Your weekly review', 'message' => "Hi Cleo,\nSee <b>below</b>.",
        ])->assertOk();

        Mail::assertSent(ClientReviewMail::class, function (ClientReviewMail $mail) {
            $html = $mail->render();
            $this->assertStringContainsString('Weekly business review', $html);
            $this->assertStringContainsString('Lena Lead shared', $html);
            $this->assertStringContainsString('&lt;b&gt;below&lt;/b&gt;', $html, 'the personal message is escaped');
            $this->assertStringContainsString('/reviews/weekly?client=acme', $html);

            return $mail->hasTo('cleo@client.test') && $mail->hasSubject('Your weekly review') && $mail->hasReplyTo($this->lead->email);
        });
    }
}
