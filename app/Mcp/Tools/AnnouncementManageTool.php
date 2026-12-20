<?php

declare(strict_types=1);

namespace Modules\Announcement\Mcp\Tools;

use App\Mcp\Attributes\ReadOnlyActions;
use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Modules\Announcement\Models\Announcement;
use Modules\Announcement\Services\AnnouncementDataService;

#[Name('announcement-manage-tool')]
#[Description('List, inspect, load templates, create/update drafts, preview publish impact, publish, archive, or delete school-scoped announcements (Admin only).')]
#[IsDestructive]
#[ReadOnlyActions(['list', 'get', 'templates', 'preview_publish'])]
final class AnnouncementManageTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    private const array VIEW_PERMISSIONS = [
        'ViewAny:Announcement',
        'View:Announcement',
        'view_announcements',
        'manage_announcements',
    ];

    private const array CREATE_PERMISSIONS = [
        'Create:Announcement',
        'manage_announcements',
    ];

    private const array UPDATE_PERMISSIONS = [
        'Update:Announcement',
        'manage_announcements',
    ];

    private const array DELETE_PERMISSIONS = [
        'Delete:Announcement',
        'manage_announcements',
    ];

    public static function isSafeLink(?string $link): bool
    {
        if ($link === null || mb_trim($link) === '') {
            return true;
        }

        $trimmed = mb_trim($link);
        if (str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            return true;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && ! empty($parts['host']);
    }

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin([
            ...self::VIEW_PERMISSIONS,
            ...self::CREATE_PERMISSIONS,
            ...self::UPDATE_PERMISSIONS,
            ...self::DELETE_PERMISSIONS,
        ]);
    }

    public function handle(Request $request): ResponseFactory
    {
        $rawAction = mb_strtolower(mb_trim((string) $request->get('action', 'list')));
        $isReadOnlyAction = in_array($rawAction, ['list', 'get', 'templates', 'preview_publish'], true);

        $user = $isReadOnlyAction ? $this->requireAdmin($request) : $this->requireAdminWrite($request);
        $school = $this->school(forMutation: ! $isReadOnlyAction);

        $safeLinkRule = static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== null && $value !== '' && (! is_string($value) || ! self::isSafeLink($value))) {
                $fail('The link must be an http://, https://, or relative / path.');
            }
        };

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['list', 'get', 'templates', 'create', 'update', 'preview_publish', 'publish', 'archive', 'delete'])],
            'announcement_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', Rule::in(['draft', 'published', 'archived'])],
            'query' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'title' => ['nullable', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:10000'],
            'type' => ['nullable', 'string', Rule::in(['info', 'warning', 'danger', 'success', 'maintenance', 'enrollment', 'update'])],
            'priority' => ['nullable', 'string', Rule::in(['urgent', 'high', 'medium', 'low'])],
            'visibility_scope' => ['nullable', 'string', Rule::in(['global', 'authenticated_only', 'guest_only', 'role_based'])],
            'audience_roles' => ['nullable', 'array'],
            'audience_roles.*' => ['string', Rule::in(Announcement::ROLE_OPTIONS)],
            'display_locations' => ['nullable', 'array'],
            'display_locations.*' => ['string', Rule::in(Announcement::LOCATION_OPTIONS)],
            'display_mode' => ['nullable', 'string', Rule::in(['banner', 'toast', 'modal'])],
            'requires_acknowledgment' => ['nullable', 'boolean'],
            'link' => ['nullable', 'string', 'max:500', $safeLinkRule],
            'action_label' => ['nullable', 'string', 'max:80'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        return match ($validated['action']) {
            'templates' => $this->handleTemplates($user),
            'list' => $this->handleList($user, $school->id, $validated),
            'get' => $this->handleGet($user, $school->id, $validated),
            'preview_publish' => $this->handlePreviewPublish($user, $school->id, $validated),
            'create' => $this->handleCreate($user, $school->id, $validated),
            'update' => $this->handleUpdate($user, $school->id, $validated),
            'publish' => $this->handlePublish($user, $school->id, $validated),
            'archive' => $this->handleArchive($user, $school->id, $validated),
            'delete' => $this->handleDelete($user, $school->id, $validated),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'get', 'templates', 'create', 'update', 'preview_publish', 'publish', 'archive', 'delete'])->description('Operation to perform. Run templates/list/get/preview_publish before mutating actions.')->required(),
            'announcement_id' => $schema->integer()->min(1)->description('Target announcement ID (required for get, update, preview_publish, publish, archive, delete).'),
            'status' => $schema->string()->enum(['draft', 'published', 'archived'])->description('Optional status filter for list.'),
            'query' => $schema->string()->max(120)->description('Optional search text for list.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum rows to return for list (1-50, default 20).'),
            'title' => $schema->string()->max(255)->description('Announcement title (required for create).'),
            'content' => $schema->string()->max(10000)->description('Announcement body content (required for create).'),
            'type' => $schema->string()->enum(['info', 'warning', 'danger', 'success', 'maintenance', 'enrollment', 'update'])->description('Announcement type.'),
            'priority' => $schema->string()->enum(['urgent', 'high', 'medium', 'low'])->description('Announcement priority.'),
            'visibility_scope' => $schema->string()->enum(['global', 'authenticated_only', 'guest_only', 'role_based'])->description('Audience visibility scope.'),
            'audience_roles' => $schema->array()->items($schema->string()->enum(Announcement::ROLE_OPTIONS))->description('Target audience roles when visibility_scope is role_based.'),
            'display_locations' => $schema->array()->items($schema->string()->enum(Announcement::LOCATION_OPTIONS))->description('Target portal display locations.'),
            'display_mode' => $schema->string()->enum(['banner', 'toast', 'modal'])->description('Display presentation style.'),
            'requires_acknowledgment' => $schema->boolean()->description('Whether recipients must acknowledge the announcement.'),
            'link' => $schema->string()->max(500)->description('Optional safe http://, https://, or relative / action link.'),
            'action_label' => $schema->string()->max(80)->description('Optional call-to-action button label.'),
            'starts_at' => $schema->string()->description('Optional ISO-8601 start date/time.'),
            'ends_at' => $schema->string()->description('Optional ISO-8601 end date/time.'),
            'expires_at' => $schema->string()->description('Optional ISO-8601 expiration date/time.'),
            'confirm' => $schema->boolean()->description('Set true after explicit administrator confirmation for publish, archive, or delete.'),
        ];
    }

    private function handleTemplates(\App\Models\User $user): ResponseFactory
    {
        $this->requireAnyPermission($user, self::VIEW_PERMISSIONS, 'You are not permitted to view announcements.');

        return Response::structured([
            'templates' => app(AnnouncementDataService::class)->getTemplates(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleList(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, self::VIEW_PERMISSIONS, 'You are not permitted to view announcements.');

        $limit = (int) ($validated['limit'] ?? 20);
        $query = Announcement::query()->where('school_id', $schoolId);

        if (isset($validated['status'])) {
            $query->where('status', $validated['status']);
        }
        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }
        if (isset($validated['priority'])) {
            $query->where('priority', $validated['priority']);
        }
        if (isset($validated['query']) && mb_trim((string) $validated['query']) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_trim((string) $validated['query'])).'%';
            $query->where(function (Builder $b) use ($like): void {
                $b->where('title', 'like', $like)->orWhere('content', 'like', $like);
            });
        }

        $items = $query->latest('id')->limit($limit)->get()->map($this->serialize(...))->values()->all();

        return Response::structured([
            'school_id' => $schoolId,
            'count' => count($items),
            'announcements' => $items,
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleGet(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, self::VIEW_PERMISSIONS, 'You are not permitted to view announcements.');
        $announcement = $this->findSchoolAnnouncement($schoolId, $validated['announcement_id'] ?? null);

        return Response::structured(['announcement' => $this->serialize($announcement)]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handlePreviewPublish(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, self::UPDATE_PERMISSIONS, 'You are not permitted to publish announcements.');
        $announcement = $this->findSchoolAnnouncement($schoolId, $validated['announcement_id'] ?? null);

        return Response::structured([
            'preview' => true,
            'requires_confirmation' => true,
            'school_id' => $schoolId,
            'announcement' => $this->serialize($announcement),
            'impact' => [
                'visibility_scope' => $announcement->visibility_scope ?? 'global',
                'audience_roles' => $announcement->audience_roles ?? [],
                'display_locations' => $announcement->display_locations ?? ['all'],
                'display_mode' => $announcement->display_mode ?? 'banner',
                'priority' => $announcement->priority ?? 'medium',
                'requires_acknowledgment' => (bool) $announcement->requires_acknowledgment,
            ],
            'next_step' => 'Ask the administrator to confirm, then call announcement-manage-tool with action="publish", announcement_id='.$announcement->id.', and confirm=true.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleCreate(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, self::CREATE_PERMISSIONS, 'You are not permitted to create announcements.');

        $title = mb_trim((string) ($validated['title'] ?? ''));
        $content = mb_trim((string) ($validated['content'] ?? ''));
        if ($title === '' || $content === '') {
            throw new InvalidArgumentException('Both title and content are required to create an announcement draft.');
        }

        $announcement = Announcement::query()->create([
            'school_id' => $schoolId,
            'created_by' => $user->id,
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
            'content' => $content,
            'status' => 'draft',
            'is_active' => false,
            'is_global' => true,
            'type' => $validated['type'] ?? 'info',
            'priority' => $validated['priority'] ?? 'medium',
            'visibility_scope' => $validated['visibility_scope'] ?? 'authenticated_only',
            'audience_roles' => $validated['audience_roles'] ?? [],
            'display_locations' => $validated['display_locations'] ?? ['all'],
            'display_mode' => $validated['display_mode'] ?? 'banner',
            'requires_acknowledgment' => (bool) ($validated['requires_acknowledgment'] ?? false),
            'link' => $validated['link'] ?? null,
            'action_label' => $validated['action_label'] ?? null,
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'expires_at' => $validated['expires_at'] ?? null,
        ]);

        return Response::structured([
            'created' => true,
            'announcement' => $this->serialize($announcement),
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleUpdate(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, self::UPDATE_PERMISSIONS, 'You are not permitted to update announcements.');
        $announcement = $this->findSchoolAnnouncement($schoolId, $validated['announcement_id'] ?? null);

        $updatable = [
            'title', 'content', 'type', 'priority', 'visibility_scope', 'audience_roles',
            'display_locations', 'display_mode', 'requires_acknowledgment', 'link',
            'action_label', 'starts_at', 'ends_at', 'expires_at',
        ];

        $changes = [];
        foreach ($updatable as $field) {
            if (array_key_exists($field, $validated)) {
                $changes[$field] = $validated[$field];
            }
        }

        if ($changes === []) {
            throw new InvalidArgumentException('Provide at least one updatable field.');
        }

        $announcement->fill($changes);
        $announcement->save();

        return Response::structured([
            'updated' => true,
            'announcement' => $this->serialize($announcement->fresh()),
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handlePublish(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, self::UPDATE_PERMISSIONS, 'You are not permitted to publish announcements.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Publishing an announcement requires confirm=true after running action="preview_publish".');
        }

        $announcement = $this->findSchoolAnnouncement($schoolId, $validated['announcement_id'] ?? null);
        $announcement->update([
            'status' => 'published',
            'is_active' => true,
            'published_at' => $announcement->published_at ?? now(),
        ]);

        return Response::structured([
            'published' => true,
            'announcement' => $this->serialize($announcement->fresh()),
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleArchive(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, self::UPDATE_PERMISSIONS, 'You are not permitted to archive announcements.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Archiving an announcement requires confirm=true.');
        }

        $announcement = $this->findSchoolAnnouncement($schoolId, $validated['announcement_id'] ?? null);
        $announcement->update([
            'status' => 'archived',
            'is_active' => false,
        ]);

        return Response::structured([
            'archived' => true,
            'announcement' => $this->serialize($announcement->fresh()),
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function handleDelete(\App\Models\User $user, int $schoolId, array $validated): ResponseFactory
    {
        $this->requireAnyPermission($user, self::DELETE_PERMISSIONS, 'You are not permitted to delete announcements.');
        if (! $this->parseBoolean($validated['confirm'] ?? false)) {
            throw new InvalidArgumentException('Deleting an announcement requires confirm=true.');
        }

        $announcement = $this->findSchoolAnnouncement($schoolId, $validated['announcement_id'] ?? null);
        $id = $announcement->id;
        $announcement->delete();

        return Response::structured([
            'deleted' => true,
            'announcement_id' => $id,
        ]);
    }

    private function findSchoolAnnouncement(int $schoolId, mixed $rawId): Announcement
    {
        $id = is_numeric($rawId) ? (int) $rawId : 0;
        if ($id <= 0) {
            throw new InvalidArgumentException('A valid announcement_id is required.');
        }

        $announcement = Announcement::query()
            ->where('school_id', $schoolId)
            ->whereKey($id)
            ->first();

        if (! $announcement instanceof Announcement) {
            throw new AuthorizationException("Announcement #{$id} was not found in the active school.");
        }

        return $announcement;
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(Announcement $announcement): array
    {
        return [
            'id' => $announcement->id,
            'school_id' => $announcement->school_id,
            'title' => $announcement->title,
            'slug' => $announcement->slug,
            'content' => $announcement->content,
            'status' => $announcement->status,
            'is_active' => (bool) $announcement->is_active,
            'type' => $announcement->type,
            'priority' => $announcement->priority,
            'visibility_scope' => $announcement->visibility_scope,
            'audience_roles' => $announcement->audience_roles ?? [],
            'display_locations' => $announcement->display_locations ?? [],
            'display_mode' => $announcement->display_mode,
            'requires_acknowledgment' => (bool) $announcement->requires_acknowledgment,
            'link' => $announcement->link,
            'action_label' => $announcement->action_label,
            'published_at' => $announcement->published_at?->toIso8601String(),
            'starts_at' => $announcement->starts_at?->toIso8601String(),
            'ends_at' => $announcement->ends_at?->toIso8601String(),
            'expires_at' => $announcement->expires_at?->toIso8601String(),
        ];
    }
}
