<?php

namespace App\Services\Collaboration;

use App\Enums\Marketplace;
use App\Enums\Permission;
use App\Enums\Role;
use App\Mail\ClientReviewMail;
use App\Models\ReviewComment;
use App\Models\ReviewDocument;
use App\Models\ReviewSection;
use App\Models\ReviewSectionVersion;
use App\Models\User;
use App\Support\HtmlSanitizer;
use App\Support\Reporting\Calc;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Weekly / monthly business reviews. A document is created per client, type and period on
 * first read, with one section per marketplace. Numbers (KPIs, movers, risks) are always
 * computed live; the narrative, status, comments and versions are persisted.
 *
 * First drafts are generated from the numbers by a template ("System draft"). AI drafting is a
 * separate workstream.
 */
class ReviewService
{
    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly AlertService $alerts,
        private readonly ActivityLogger $activity,
    ) {}

    public function document(ReportQuery $q, string $type): ReviewDocument
    {
        if ($type === 'monthly') {
            $q->forceWholeMonth();
        }

        return ReviewDocument::query()->firstOrCreate(
            ['client_id' => $q->client->id, 'type' => $type, 'period_from' => $q->current->from, 'period_to' => $q->current->to],
            ['recipients' => $q->client->users()->where('role', Role::ClientViewer)->pluck('email')->all()],
        );
    }

    private function section(ReportQuery $q, ReviewDocument $doc, string $mp): ReviewSection
    {
        return ReviewSection::query()->firstOrCreate(
            ['review_document_id' => $doc->id, 'marketplace' => $mp],
            ['status' => 'draft', 'narrative_html' => $this->draft($q, $mp), 'updated_by_name' => 'System draft'],
        );
    }

    /** GET /reviews/:type → ReviewDocument */
    public function get(ReportQuery $q, string $type): array
    {
        $doc = $this->document($q, $type);
        $sections = array_map(fn ($mp) => $this->sectionPayload($q, $this->section($q, $doc, $mp)), $q->mps);

        $versions = ReviewSectionVersion::query()
            ->join('review_sections as s', 's.id', '=', 'review_section_versions.review_section_id')
            ->where('s.review_document_id', $doc->id)
            ->orderByDesc('review_section_versions.created_at')
            ->orderByDesc('review_section_versions.id')
            ->limit(30)
            ->get(['review_section_versions.*', 's.marketplace'])
            ->map(fn ($v) => [
                'id' => (string) $v->id,
                'label' => 'v'.$v->number,
                'author' => $v->author_name,
                'createdAt' => $v->created_at->toIso8601ZuluString(),
                'marketplace' => $v->marketplace,
                'summary' => $v->summary,
            ])->all();

        $label = $type === 'weekly' ? 'Weekly business review' : 'Monthly business review';

        return [
            'id' => (string) $doc->id,
            'type' => $type,
            'title' => "$label · {$q->client->name}",
            'period' => $q->periodContext(),
            'sections' => $sections,
            'versions' => $versions,
            'recipients' => $doc->recipients ?? [],
        ];
    }

    /** PATCH /reviews/:type/:marketplace → ReviewSection */
    public function update(ReportQuery $q, string $type, string $mp, array $patch, User $user): ?array
    {
        if (! in_array($mp, $q->client->marketplaceCodes(), true)) {
            return null;
        }
        $doc = $this->document($q, $type);
        $section = $this->section($q, $doc, $mp);

        $newStatus = $patch['status'] ?? null;
        if (array_key_exists('narrativeHtml', $patch) && ! $user->hasPermission(Permission::ReviewsEdit)) {
            throw new AuthorizationException('Your role cannot edit reviews.');
        }
        if ($newStatus !== null && $newStatus !== $section->status) {
            $needsApprove = $newStatus === 'approved' || $section->status === 'approved';
            $needed = $needsApprove ? Permission::ReviewsApprove : Permission::ReviewsEdit;
            if (! $user->hasPermission($needed)) {
                throw new AuthorizationException($needsApprove ? 'Your role cannot approve reviews.' : 'Your role cannot edit reviews.');
            }
        }
        if ($section->status === 'approved' && array_key_exists('narrativeHtml', $patch) && $newStatus === null) {
            throw new AuthorizationException('Approved sections are locked. Move the section back to draft first.');
        }

        DB::transaction(function () use ($section, $patch, $newStatus, $user, $q, $type, $mp) {
            $summary = [];
            $name = $user->name ?: $user->email;
            if (array_key_exists('narrativeHtml', $patch)) {
                $section->narrative_html = HtmlSanitizer::clean((string) $patch['narrativeHtml']);
                $summary[] = 'Edited the narrative';
            }
            if ($newStatus !== null && $newStatus !== $section->status) {
                $section->status = $newStatus;
                $summary[] = 'Status set to '.str_replace('_', ' ', $newStatus);
                if ($newStatus === 'approved') {
                    $section->fill(['approved_by_id' => $user->id, 'approved_by_name' => $name, 'approved_at' => now()]);
                } else {
                    $section->fill(['approved_by_id' => null, 'approved_by_name' => null, 'approved_at' => null]);
                }
            }
            if (! $summary) {
                return;
            }
            $section->fill(['updated_by_id' => $user->id, 'updated_by_name' => $name])->save();
            ReviewSectionVersion::create([
                'review_section_id' => $section->id,
                'user_id' => $user->id,
                'author_name' => $name,
                'number' => (int) ReviewSectionVersion::query()->where('review_section_id', $section->id)->max('number') + 1,
                'summary' => implode('; ', $summary),
                'status' => $section->status,
                'narrative_html' => $section->narrative_html,
                'created_at' => now(),
            ]);
            $this->activity->log(
                $q->client,
                $user,
                $newStatus === 'approved' ? 'approved' : 'edited',
                "$mp section of the $type review",
                $newStatus === 'approved' ? 'i-lucide-check-circle' : 'i-lucide-pencil',
            );
        });

        return $this->sectionPayload($q, $section->fresh());
    }

    /* ── Comments ── */

    private function comment(ReviewComment $c): array
    {
        return [
            'id' => (string) $c->id,
            'author' => $c->author_name,
            'body' => $c->body,
            'createdAt' => $c->created_at->toIso8601ZuluString(),
            'resolved' => $c->resolved_at !== null,
            'replies' => $c->replies->map(fn (ReviewComment $r) => [
                'id' => (string) $r->id,
                'author' => $r->author_name,
                'body' => $r->body,
                'createdAt' => $r->created_at->toIso8601ZuluString(),
            ])->all(),
        ];
    }

    /** The section of this period's document, or null when the client does not sell there */
    private function sectionFor(ReportQuery $q, string $type, string $mp): ?ReviewSection
    {
        if (! in_array($mp, $q->client->marketplaceCodes(), true)) {
            return null;
        }

        return $this->section($q, $this->document($q, $type), $mp);
    }

    /** POST /reviews/:type/:mp/comments → Comment (the whole thread the new comment belongs to) */
    public function addComment(ReportQuery $q, string $type, string $mp, string $body, ?string $parentId, User $user): ?array
    {
        $section = $this->sectionFor($q, $type, $mp);
        if (! $section) {
            return null;
        }
        $parent = null;
        if ($parentId !== null) {
            // Replies attach to a top-level comment of the same section only
            $parent = ReviewComment::query()->where('review_section_id', $section->id)->whereNull('parent_id')->find($parentId);
            abort_if(! $parent, 404, 'Comment not found');
        }
        $c = ReviewComment::create([
            'review_section_id' => $section->id,
            'parent_id' => $parent?->id,
            'user_id' => $user->id,
            'author_name' => $user->name ?: $user->email,
            'body' => $body,
        ]);
        $this->activity->log($q->client, $user, 'commented on', "$mp section of the $type review", 'i-lucide-message-square');

        return $this->comment(($parent ?? $c)->fresh('replies'));
    }

    /** PATCH /reviews/:type/:mp/comments/:id → Comment */
    public function resolveComment(ReportQuery $q, string $type, string $mp, string $id, bool $resolved): ?array
    {
        $section = $this->sectionFor($q, $type, $mp);
        $c = $section ? ReviewComment::query()->where('review_section_id', $section->id)->whereNull('parent_id')->find($id) : null;
        if (! $c) {
            return null;
        }
        $c->forceFill(['resolved_at' => $resolved ? ($c->resolved_at ?? now()) : null])->save();

        return $this->comment($c->fresh('replies'));
    }

    /* ── Versions ── */

    /** POST /reviews/:type/versions/:id/restore → ReviewSection: the version's narrative becomes current */
    public function restore(ReportQuery $q, string $type, string $versionId, User $user): ?array
    {
        $doc = $this->document($q, $type);
        $version = ReviewSectionVersion::query()
            ->join('review_sections as s', 's.id', '=', 'review_section_versions.review_section_id')
            ->where('s.review_document_id', $doc->id)
            ->where('review_section_versions.id', $versionId)
            ->first(['review_section_versions.*']);
        if (! $version) {
            return null;
        }
        $section = ReviewSection::query()->findOrFail($version->review_section_id);
        if ($section->status === 'approved') {
            throw new HttpException(409, 'Approved sections are locked. Move the section back to draft first.');
        }
        $name = $user->name ?: $user->email;
        DB::transaction(function () use ($section, $version, $user, $name, $q, $type) {
            $section->fill(['narrative_html' => $version->narrative_html, 'updated_by_id' => $user->id, 'updated_by_name' => $name])->save();
            ReviewSectionVersion::create([
                'review_section_id' => $section->id,
                'user_id' => $user->id,
                'author_name' => $name,
                'number' => (int) ReviewSectionVersion::query()->where('review_section_id', $section->id)->max('number') + 1,
                'summary' => 'Restored v'.$version->number,
                'status' => $section->status,
                'narrative_html' => $section->narrative_html,
                'created_at' => now(),
            ]);
            $this->activity->log($q->client, $user, 'restored', "{$section->marketplace} section of the $type review (v{$version->number})", 'i-lucide-history');
        });

        return $this->sectionPayload($q, $section->fresh());
    }

    /* ── Send to client ── */

    /**
     * POST /reviews/:type/send. Recipients must be people with access to this client (the app's
     * own users), so a review cannot be mailed outside the client's team by mistake. Goes through
     * the configured mailer (MAIL_MAILER; "log" locally, so nothing leaves the machine).
     *
     * @param  list<string>  $recipients
     */
    public function send(ReportQuery $q, string $type, array $recipients, string $subject, string $message, User $user): array
    {
        $recipients = array_values(array_unique(array_map(fn ($e) => mb_strtolower(trim($e)), $recipients)));
        $allowed = $q->client->users()->pluck('email')->map(fn ($e) => mb_strtolower($e))->all();
        $unknown = array_values(array_diff($recipients, $allowed));
        if ($unknown) {
            throw ValidationException::withMessages(['recipients' => implode(', ', $unknown).' '.(count($unknown) === 1 ? 'is not a user' : 'are not users')." of {$q->client->name}. Invite them first."]);
        }
        $doc = $this->document($q, $type);
        $data = $this->get($q, $type);
        $sections = array_map(fn ($s) => [
            'marketplace' => $s['marketplace'],
            'currency' => $s['currency'],
            'kpis' => $s['kpis'],
            'narrativeHtml' => HtmlSanitizer::clean($s['narrativeHtml']),
        ], $data['sections']);
        $url = rtrim((string) config('zonalytics.frontend_url'), '/')."/reviews/$type?".http_build_query([
            'client' => $q->client->slug, 'from' => $q->current->from, 'to' => $q->current->to,
        ]);
        foreach ($recipients as $to) {
            Mail::to($to)->send(new ClientReviewMail(
                subjectLine: $subject,
                messageText: $message,
                typeLabel: $type === 'weekly' ? 'Weekly business review' : 'Monthly business review',
                clientName: $q->client->name,
                periodLabel: self::rangeLabel($q->current),
                comparisonLabel: self::rangeLabel($q->previousOrDefault()),
                sections: $sections,
                senderName: trim((string) $user->name) ?: $user->email,
                senderEmail: $user->email,
                reviewUrl: $url,
            ));
        }
        $doc->forceFill(['recipients' => $recipients])->save();
        $this->activity->log($q->client, $user, 'sent', "the $type review to ".count($recipients).' recipient'.(count($recipients) === 1 ? '' : 's'), 'i-lucide-send');

        return [
            'ok' => true,
            'sentTo' => $recipients,
            'notApproved' => array_values(array_map(fn ($s) => $s['marketplace'], array_filter($data['sections'], fn ($s) => $s['status'] !== 'approved'))),
        ];
    }

    /** ReviewSection with live numbers */
    /** "Nov 10 – 16, 2026", "Oct 27 – Nov 2, 2026", "Dec 29, 2025 – Jan 4, 2026" */
    private static function rangeLabel(DateRange $r): string
    {
        $from = CarbonImmutable::parse($r->from);
        $to = CarbonImmutable::parse($r->to);
        if ($from->isSameDay($to)) {
            return $to->format('M j, Y');
        }
        if ($from->year !== $to->year) {
            return $from->format('M j, Y').' – '.$to->format('M j, Y');
        }

        return $from->format('M j').' – '.($from->month === $to->month ? $to->format('j, Y') : $to->format('M j, Y'));
    }

    private function sectionPayload(ReportQuery $q, ReviewSection $s): array
    {
        $mp = $s->marketplace;
        $scope = $q->scope->withMarketplaces([$mp], false);
        $f = $this->metrics->totals($scope, $q->current);
        $p = $this->metrics->totals($scope, $q->previousOrDefault());
        $movers = $this->movers($q, $mp);

        $comments = ReviewComment::query()
            ->where('review_section_id', $s->id)
            ->whereNull('parent_id')
            ->with('replies')
            ->orderBy('created_at')
            ->get()
            ->map(fn (ReviewComment $c) => $this->comment($c))->all();

        return [
            'marketplace' => $mp,
            'currency' => Marketplace::from($mp)->currency(),
            'status' => $s->status,
            'narrativeHtml' => (string) $s->narrative_html,
            'kpis' => [
                'sales' => Calc::metric($f['sales'], $p['sales']),
                'units' => Calc::metric($f['units'], $p['units'], 0),
                'tacos' => Calc::metric(Facts::tacos($f), Facts::tacos($p), 4),
                'margin' => Calc::metric(Facts::margin($f), Facts::margin($p), 4),
            ],
            'gainers' => $movers['gainers'],
            'losers' => $movers['losers'],
            'risks' => array_map(
                fn ($a) => ['severity' => $a['severity'], 'text' => $a['title']],
                $this->alerts->open($q->client, [$mp], 4),
            ),
            'comments' => $comments,
            'updatedAt' => $s->updated_at->toIso8601ZuluString(),
            'updatedBy' => $s->updated_by_name,
            'approvedBy' => $s->status === 'approved' ? $s->approved_by_name : null,
        ];
    }

    /** @return array{gainers: list<array>, losers: list<array>} */
    private function movers(ReportQuery $q, string $mp): array
    {
        $scope = $q->scope->withMarketplaces([$mp], false);
        $cur = $this->metrics->byAsin($scope, $q->current);
        $prev = $this->metrics->byAsin($scope, $q->previousOrDefault());
        $rows = [];
        foreach ($q->catalog->products as $p) {
            if (! in_array($mp, $q->catalog->marketplacesOf($p), true)) {
                continue;
            }
            $c = $cur[$p->asin]['sales'] ?? 0.0;
            $pr = $prev[$p->asin]['sales'] ?? 0.0;
            $rows[] = ['asin' => $p->asin, 'title' => $p->shortTitle(), 'sales' => round($c, 2), 'change' => Calc::change($c, $pr) ?? 0, 'delta' => round($c - $pr, 2)];
        }
        usort($rows, fn ($a, $b) => $b['delta'] <=> $a['delta']);

        return [
            'gainers' => array_slice(array_values(array_filter($rows, fn ($r) => $r['delta'] > 0)), 0, 5),
            'losers' => array_slice(array_values(array_filter(array_reverse($rows), fn ($r) => $r['delta'] < 0)), 0, 5),
        ];
    }

    /** Template first draft from the section's own numbers */
    private function draft(ReportQuery $q, string $mp): string
    {
        $scope = $q->scope->withMarketplaces([$mp], false);
        $f = $this->metrics->totals($scope, $q->current);
        if ($f['sales'] == 0 && $f['units'] == 0) {
            return '<p>No sales data has been loaded for this period yet.</p>';
        }
        $p = $this->metrics->totals($scope, $q->previousOrDefault());
        $currency = Marketplace::from($mp)->currency();
        $m = $this->movers($q, $mp);
        $change = Calc::change($f['sales'], $p['sales']) ?? 0;
        $tacos = Facts::tacos($f);
        $ceiling = config('zonalytics.reporting.tacos_ceiling');
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
        $g = $m['gainers'][0] ?? null;
        $l = $m['losers'][0] ?? null;

        $html = '<p><strong>Sales were '.$e(Calc::money($f['sales'], $currency)).', '.($change >= 0 ? 'up' : 'down').' '.Calc::pct(abs($change))
            .'</strong> versus the comparison period on '.number_format($f['units']).' units. '
            .($g ? 'Growth was led by <strong>'.$e($g['title']).'</strong> (+'.$e(Calc::money($g['delta'], $currency)).'). ' : '')
            .($l ? 'The biggest drag was <strong>'.$e($l['title']).'</strong> ('.$e(Calc::money($l['delta'], $currency)).').' : '')
            .'</p>';
        $html .= '<p>TACoS finished at <strong>'.Calc::pct($tacos).'</strong> ('.($tacos <= $ceiling ? 'inside' : 'above').' the '.Calc::pct($ceiling).' ceiling), '
            .($tacos > Facts::tacos($p) ? 'up' : 'down').' from '.Calc::pct(Facts::tacos($p)).'. Ad sales made up '.Calc::pct(Facts::adShare($f))
            .' of revenue and contribution margin was '.Calc::pct(Facts::margin($f)).'.</p>';
        $risks = $this->alerts->open($q->client, [$mp], 2);
        $html .= $risks
            ? '<p>Watch items: '.$e(implode('; ', array_column($risks, 'title'))).'.</p>'
            : '<p>No open risks this period.</p>';

        return $html;
    }
}
