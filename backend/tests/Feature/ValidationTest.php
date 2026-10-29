<?php

namespace Tests\Feature;

use App\Enums\Role;
use PHPUnit\Framework\Attributes\DataProvider;

class ValidationTest extends ApiTestCase
{
    public static function badQueries(): array
    {
        return [
            'missing client' => ['/api/overview?marketplace=US', 'client'],
            'unknown marketplace' => ['/api/overview?client=acme&marketplace=FR', 'marketplace'],
            'bad date' => ['/api/sales?client=acme&from=2026-13-01&to=2026-12-01', 'from'],
            'from after to' => ['/api/sales?client=acme&from=2026-10-10&to=2026-10-01', 'to'],
            'range too long' => ['/api/sales?client=acme&from=2020-01-01&to=2026-01-01', 'to'],
            'bad compare' => ['/api/sales?client=acme&compare=yesterday', 'compare'],
            'page size too big' => ['/api/sales/asins?client=acme&pageSize=1000', 'pageSize'],
            'sort injection' => ['/api/products?client=acme&sort=sales;drop', 'sort'],
            'bad granularity' => ['/api/sales?client=acme&granularity=hour', 'granularity'],
            'bad stock status' => ['/api/inventory?client=acme&status=fine', 'status'],
            'bad ad type' => ['/api/advertising/campaigns?client=acme&type=XX', 'type'],
            'bad alert severity' => ['/api/alerts?client=acme&severity=urgent', 'severity'],
        ];
    }

    #[DataProvider('badQueries')]
    public function test_invalid_query_parameters_are_rejected(string $url, string $field): void
    {
        $this->makeClient('acme');
        $this->as($this->makeUser(Role::Admin))->getJson($url)
            ->assertStatus(422)
            ->assertJsonPath('statusCode', 422)
            ->assertJsonValidationErrors([$field]);
    }

    public function test_invalid_bodies_are_rejected(): void
    {
        $client = $this->makeClient('acme');
        $admin = $this->makeUser(Role::Admin);
        $cat = $this->makeCatalog($client);
        $alert = $this->makeAlert($client);
        $task = $this->makeTask($client);

        $this->as($admin)->postJson("/api/products/{$cat['a']->asin}/notes?client=acme", ['body' => '   '])
            ->assertStatus(422)->assertJsonPath('errors.body.0', 'Note is empty');
        $this->as($admin)->patchJson("/api/alerts/{$alert->id}?client=acme", ['status' => 'deleted'])->assertStatus(422)->assertJsonValidationErrors(['status']);
        $this->as($admin)->patchJson("/api/alerts/{$alert->id}?client=acme", ['snoozedUntil' => 'tomorrow'])->assertStatus(422);
        $this->as($admin)->postJson('/api/alerts/bulk?client=acme', ['ids' => []])->assertStatus(422)->assertJsonValidationErrors(['ids']);
        $this->as($admin)->patchJson("/api/workspace/tasks/{$task->id}?client=acme", ['status' => 'blocked'])->assertStatus(422);
        $this->as($admin)->putJson('/api/alerts/rules/rule_x', ['name' => 'x', 'metric' => 'tacos'])->assertStatus(422)->assertJsonValidationErrors(['condition', 'threshold', 'marketplace', 'channel', 'severity', 'enabled']);
        $this->as($admin)->putJson('/api/alerts/rules/bad id!', ['name' => 'x'])->assertStatus(422);
        $this->as($admin)->putJson('/api/settings/profile', ['timezone' => 'Mars/Olympus'])->assertStatus(422)->assertJsonValidationErrors(['timezone']);
        $this->as($admin)->putJson('/api/settings/profile', ['avatarUrl' => 'javascript:alert(1)'])->assertStatus(422);
        $this->as($admin)->putJson('/api/settings/profile', ['defaultMarketplace' => 'DE'])->assertStatus(422);
        $this->as($admin)->putJson('/api/settings/goals?client=acme', [
            ['marketplace' => 'US', 'month' => '2026-13', 'salesTarget' => -5, 'marginTarget' => 3, 'tacosCeiling' => 2],
        ])->assertStatus(422)->assertJsonValidationErrors(['goals.0.month', 'goals.0.salesTarget', 'goals.0.marginTarget', 'goals.0.tacosCeiling']);
        $this->as($admin)->putJson('/api/settings/notifications', ['digest' => 'hourly'])->assertStatus(422);
        $this->as($admin)->postJson('/api/settings/clients', ['name' => 'X', 'marketplaces' => ['US', 'US'], 'timezone' => 'UTC'])->assertStatus(422);
        $this->as($admin)->postJson('/api/ask'.$this->q('acme'), ['question' => ''])->assertStatus(422)->assertJsonValidationErrors(['question']);
        $this->as($admin)->patchJson('/api/reviews/weekly/US'.$this->q('acme'), ['status' => 'published'])->assertStatus(422);
    }

    public function test_unknown_records_and_routes_are_404_with_the_error_shape(): void
    {
        $this->makeClient('acme');
        $admin = $this->makeUser(Role::Admin);

        $this->as($admin)->patchJson('/api/alerts/999999?client=acme', ['read' => true])->assertNotFound()->assertJson(['statusCode' => 404, 'message' => 'Alert not found']);
        $this->as($admin)->patchJson('/api/workspace/tasks/999999?client=acme', ['status' => 'done'])->assertNotFound();
        $this->as($admin)->patchJson('/api/settings/users/999999', ['role' => 'analyst'])->assertNotFound();
        $this->as($admin)->patchJson('/api/reviews/weekly/AU'.$this->q('acme'), ['status' => 'draft'])->assertNotFound();
        $this->as($admin)->getJson('/api/reviews/yearly'.$this->q('acme'))->assertNotFound()->assertJsonStructure(['statusCode', 'statusMessage', 'message']);
        $this->as($admin)->getJson('/api/advertising/keywords'.$this->q('acme'))->assertNotFound();
    }
}
