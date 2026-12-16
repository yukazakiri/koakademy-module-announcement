<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Announcement\Models\Announcement;
use Modules\Announcement\Services\AnnouncementDataService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function announcementRole(string $name, array $permissions): Role
{
    $role = Role::query()->firstOrCreate([
        'name' => $name,
        'guard_name' => 'web',
    ]);

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $role->givePermissionTo($permissions);

    return $role;
}

it('requires authentication to view announcements page', function () {
    $response = $this->get(route('administrators.announcements.index'));

    $response->assertRedirect(route('login'));
});

it('can list announcements', function () {
    config(['inertia.testing.ensure_pages_exist' => false]);
    $role = announcementRole('admin', ['ViewAny:Announcement']);
    $admin = User::factory()->create(['role' => 'admin']);
    $admin->assignRole($role);
    Announcement::factory()->count(3)->create(['created_by' => $admin->id]);

    $response = $this->actingAs($admin)
        ->get(route('administrators.announcements.index'));

    $response->assertOk()
        ->assertInertia(
            fn ($page) => $page
                ->component('Announcement/Index')
                ->has('announcements.data', 3)
        );
});

it('can create an announcement', function () {
    $role = announcementRole('admin', ['Create:Announcement']);
    $admin = User::factory()->create(['role' => 'admin']);
    $admin->assignRole($role);

    $payload = [
        'title' => 'Test Announcement',
        'content' => 'This is a test announcement content.',
        'type' => 'info',
        'link' => '/enrollment',
        'action_label' => 'Enroll now',
        'is_active' => true,
    ];

    $response = $this->actingAs($admin)
        ->post(route('administrators.announcements.store'), $payload);

    $response->assertRedirect();

    $this->assertDatabaseHas('announcements', [
        'title' => 'Test Announcement',
        'link' => '/enrollment',
        'action_label' => 'Enroll now',
        'created_by' => $admin->id,
    ]);
});

it('can update an announcement', function () {
    $role = announcementRole('developer', ['Update:Announcement']);
    $admin = User::factory()->create(['role' => 'developer']);
    $admin->assignRole($role);

    $announcement = Announcement::factory()->create([
        'title' => 'Old Title',
        'created_by' => $admin->id,
    ]);

    $payload = [
        'title' => 'New Title',
        'content' => $announcement->content,
        'type' => $announcement->type,
        'is_active' => false,
    ];

    $response = $this->actingAs($admin)
        ->put(route('administrators.announcements.update', $announcement), $payload);

    $response->assertRedirect();

    $this->assertDatabaseHas('announcements', [
        'id' => $announcement->id,
        'title' => 'New Title',
        'is_active' => false,
    ]);
});

it('can delete an announcement', function () {
    $role = announcementRole('super_admin', ['Delete:Announcement']);
    $admin = User::factory()->create(['role' => 'super_admin']);
    $admin->assignRole($role);

    $announcement = Announcement::factory()->create([
        'created_by' => $admin->id,
    ]);

    $response = $this->actingAs($admin)
        ->delete(route('administrators.announcements.destroy', $announcement));

    $response->assertRedirect();

    $this->assertDatabaseMissing('announcements', [
        'id' => $announcement->id,
    ]);
});

it('allows targeting the school website display location when creating and updating announcements', function () {
    $role = announcementRole('admin', ['Create:Announcement', 'Update:Announcement']);
    $admin = User::factory()->create(['role' => 'admin']);
    $admin->assignRole($role);

    $response = $this->actingAs($admin)->post(route('administrators.announcements.store'), [
        'title' => 'School Website Enrollment Banner',
        'content' => 'Online enrollment is now open for BSIT and ACT.',
        'type' => 'enrollment',
        'priority' => 'high',
        'display_mode' => 'banner',
        'display_locations' => ['website'],
        'link' => '/courses',
        'action_label' => 'View open courses',
        'is_active' => true,
    ]);

    $response->assertRedirect();

    $announcement = Announcement::query()->where('title', 'School Website Enrollment Banner')->first();
    expect($announcement)->not->toBeNull()
        ->and($announcement->display_locations)->toBe(['website']);

    $updateResponse = $this->actingAs($admin)->put(route('administrators.announcements.update', $announcement), [
        'title' => 'School Website Enrollment Banner',
        'content' => 'Updated website banner copy.',
        'type' => 'enrollment',
        'display_locations' => ['website', 'enrollment'],
        'is_active' => true,
    ]);

    $updateResponse->assertRedirect();
    expect($announcement->fresh()?->display_locations)->toBe(['website', 'enrollment']);
});

it('resolves only guest-visible website announcements for the public website location', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Announcement::factory()->create([
        'title' => 'Website Banner',
        'content' => 'Visible on the public school website.',
        'status' => 'published',
        'is_global' => true,
        'is_active' => true,
        'visibility_scope' => 'global',
        'display_locations' => ['website'],
        'created_by' => $admin->id,
    ]);

    Announcement::factory()->create([
        'title' => 'Authenticated Website Notice',
        'content' => 'Should not leak to public guests.',
        'status' => 'published',
        'is_global' => true,
        'is_active' => true,
        'visibility_scope' => 'authenticated_only',
        'display_locations' => ['website'],
        'created_by' => $admin->id,
    ]);

    Announcement::factory()->create([
        'title' => 'Login Only Banner',
        'content' => 'Only shown on login.',
        'status' => 'published',
        'is_global' => true,
        'is_active' => true,
        'visibility_scope' => 'global',
        'display_locations' => ['login'],
        'created_by' => $admin->id,
    ]);

    $items = app(AnnouncementDataService::class)->getSharedBannerAnnouncements(null, 'website');

    expect($items)->toHaveCount(1)
        ->and($items[0]['title'])->toBe('Website Banner');
});
