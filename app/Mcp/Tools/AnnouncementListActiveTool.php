<?php

declare(strict_types=1);

namespace Modules\Announcement\Mcp\Tools;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Announcement\Models\Announcement;

#[Name('announcement-list-active-tool')]
#[Description('List active, published school announcements visible to the authenticated user\'s role within the active school.')]
#[IsReadOnly]
final class AnnouncementListActiveTool extends Tool
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->requireRead($request);
        $school = $this->school();

        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:120'],
            'type' => ['nullable', 'string', Rule::in(['info', 'warning', 'danger', 'success', 'maintenance', 'enrollment', 'update'])],
            'priority' => ['nullable', 'string', Rule::in(['urgent', 'high', 'medium', 'low'])],
            'location' => ['nullable', 'string', Rule::in(Announcement::LOCATION_OPTIONS)],
            'include_platform_global' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $search = mb_trim((string) ($validated['query'] ?? ''));
        $includePlatformGlobal = array_key_exists('include_platform_global', $validated)
            ? (bool) $validated['include_platform_global']
            : true;
        $limit = (int) ($validated['limit'] ?? 20);
        $persona = $this->resolvePersona($user);

        $query = Announcement::query()
            ->published()
            ->active()
            ->where(function (Builder $builder) use ($school, $includePlatformGlobal): void {
                $builder->where('school_id', $school->id);

                if ($includePlatformGlobal) {
                    $builder->orWhere(function (Builder $globalBuilder): void {
                        $globalBuilder->whereNull('school_id')
                            ->where('is_global', true);
                    });
                }
            });

        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        if (isset($validated['priority'])) {
            $query->where('priority', $validated['priority']);
        }

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function (Builder $searchBuilder) use ($like): void {
                $searchBuilder->where('title', 'like', $like)
                    ->orWhere('content', 'like', $like);
            });
        }

        $locationFilter = $validated['location'] ?? null;

        $announcements = $query
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 WHEN 'low' THEN 4 ELSE 5 END")
            ->latest('published_at')
            ->latest('id')
            ->limit($limit * 3)
            ->get()
            ->filter(fn (Announcement $item): bool => $this->isVisibleToPersona($item, $persona, $locationFilter))
            ->take($limit)
            ->map(static fn (Announcement $item): array => [
                'id' => $item->id,
                'school_id' => $item->school_id,
                'is_platform_global' => $item->school_id === null && (bool) $item->is_global,
                'title' => $item->title,
                'content' => $item->content,
                'type' => $item->type,
                'priority' => $item->priority,
                'visibility_scope' => $item->visibility_scope,
                'audience_roles' => $item->audience_roles ?? [],
                'display_locations' => $item->display_locations ?? [],
                'display_mode' => $item->display_mode,
                'requires_acknowledgment' => (bool) $item->requires_acknowledgment,
                'link' => $item->link,
                'action_label' => $item->action_label,
                'published_at' => $item->published_at?->toIso8601String(),
                'starts_at' => $item->starts_at?->toIso8601String(),
                'ends_at' => $item->ends_at?->toIso8601String(),
                'expires_at' => $item->expires_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::structured([
            'school_id' => $school->id,
            'school_name' => $school->name,
            'persona' => $persona,
            'count' => count($announcements),
            'announcements' => $announcements,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->max(120)->description('Optional search text matching title or content.'),
            'type' => $schema->string()->enum(['info', 'warning', 'danger', 'success', 'maintenance', 'enrollment', 'update'])->description('Optional announcement category filter.'),
            'priority' => $schema->string()->enum(['urgent', 'high', 'medium', 'low'])->description('Optional priority filter.'),
            'location' => $schema->string()->enum(Announcement::LOCATION_OPTIONS)->description('Optional display location filter.'),
            'include_platform_global' => $schema->boolean()->description('Include platform-wide announcements with no school_id (defaults to true).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum number of announcements to return (1-50, default 20).'),
        ];
    }

    private function resolvePersona(User $user): string
    {
        if ($user->isMcpAdmin()) {
            return 'admin';
        }

        if ($user->isFaculty()) {
            return 'faculty';
        }

        return $user->isStudentRole() ? 'student' : 'authenticated';
    }

    private function isVisibleToPersona(Announcement $announcement, string $persona, ?string $locationFilter): bool
    {
        if (! $announcement->isActive()) {
            return false;
        }

        $scope = (string) ($announcement->visibility_scope ?: 'global');
        if ($scope === 'guest_only') {
            return $persona === 'admin';
        }

        if ($scope === 'role_based') {
            $roles = array_map('strtolower', is_array($announcement->audience_roles) ? $announcement->audience_roles : []);
            if ($roles !== [] && ! in_array($persona, $roles, true) && ! in_array('authenticated', $roles, true)) {
                return false;
            }
        }

        if ($locationFilter !== null) {
            $locations = is_array($announcement->display_locations) ? $announcement->display_locations : [];
            if ($locations !== [] && ! in_array('all', $locations, true) && ! in_array($locationFilter, $locations, true)) {
                return false;
            }
        }

        return true;
    }
}
