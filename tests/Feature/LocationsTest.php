<?php

namespace Tests\Feature;

use Tests\TestCase;

/** GET /api/locations (BE-1.5). Reads a JSON file; no database needed. */
class LocationsTest extends TestCase
{
    public function test_it_returns_the_full_tree_and_can_be_cached(): void
    {
        $response = $this->getJson('/api/locations')->assertOk()->assertJsonPath('success', true);

        $divisions = $response->json('data');
        $this->assertCount(8, $divisions);
        $this->assertSame(64, array_sum(array_map(fn ($d) => count($d['districts']), $divisions)));
        $this->assertSame(495, array_sum(array_map(
            fn ($d) => array_sum(array_map(fn ($ds) => count($ds['upazilas']), $d['districts'])),
            $divisions,
        )));
        $this->assertSame(['name', 'bn_name', 'code', 'districts'], array_keys($divisions[0]));

        $this->assertStringContainsString('max-age=86400', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
    }
}
