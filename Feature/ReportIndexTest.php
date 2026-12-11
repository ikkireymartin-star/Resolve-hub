<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_and_filters_community_reports(): void
    {
        $this->actingAs(User::factory()->create());

        Report::query()->create([
            'title' => 'Broken streetlight',
            'description' => 'The light near the park is not working.',
            'category' => 'Street Light',
            'location' => 'Community park',
        ]);
        Report::query()->create([
            'title' => 'Blocked drainage',
            'description' => 'Water is not draining.',
            'category' => 'Drainage',
            'location' => 'Main road',
            'status' => 'Resolved',
        ]);

        $this->get(route('reports.index', ['search' => 'streetlight', 'status' => 'Pending']))
            ->assertOk()
            ->assertSeeText('Broken streetlight')
            ->assertDontSeeText('Blocked drainage');
    }

    public function test_a_report_can_be_created_updated_and_deleted(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'official']));

        $this->get(route('reports.create'))
            ->assertOk()
            ->assertSeeText('Submit a community report');

        $this->post(route('reports.store'), [
            'title' => 'Broken streetlight',
            'description' => 'The light near the park is not working.',
            'category' => 'Street Light',
            'location' => 'Community park',
        ])->assertRedirect(route('reports.index'))
            ->assertSessionHas('success');

        $report = Report::query()->firstOrFail();
        $this->assertSame('Pending', $report->status);

        $this->put(route('reports.update', $report), [
            'title' => 'Streetlight repaired',
            'description' => 'The light is now working.',
            'category' => 'Street Light',
            'location' => 'Community park',
            'status' => 'Resolved',
            'priority' => 'Medium',
        ])->assertRedirect(route('reports.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('reports', [
            'report_id' => $report->report_id,
            'title' => 'Streetlight repaired',
            'status' => 'Resolved',
            'priority' => 'Medium',
        ]);

        $this->delete(route('reports.destroy', $report))
            ->assertRedirect(route('reports.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('reports', ['report_id' => $report->report_id]);
    }

    public function test_invalid_report_input_is_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        $this->from(route('reports.create'))
            ->post(route('reports.store'), [
                'title' => '',
                'description' => '',
                'category' => '',
                'location' => '',
            ])
            ->assertRedirect(route('reports.create'))
            ->assertSessionHasErrors(['title', 'description', 'category', 'location']);

        $this->assertDatabaseCount('reports', 0);
    }

    public function test_residents_cannot_manage_reports(): void
    {
        $resident = User::factory()->create(['role' => 'resident']);
        $report = Report::query()->create([
            'title' => 'Blocked drainage',
            'description' => 'Water is not draining.',
            'category' => 'Drainage',
            'location' => 'Main road',
        ]);

        $this->actingAs($resident)
            ->get(route('reports.edit', $report))
            ->assertForbidden();

        $this->put(route('reports.update', $report), [
            'title' => 'Updated report',
            'description' => 'Updated description.',
            'category' => 'Drainage',
            'location' => 'Main road',
            'status' => 'Resolved',
            'priority' => 'High',
        ])->assertForbidden();

        $this->delete(route('reports.destroy', $report))
            ->assertForbidden();

        $this->assertDatabaseHas('reports', [
            'report_id' => $report->report_id,
            'title' => 'Blocked drainage',
        ]);
    }
}
