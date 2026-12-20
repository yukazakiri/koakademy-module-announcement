<?php

declare(strict_types=1);

namespace Modules\Announcement\Mcp\Resources;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;
use Modules\Announcement\Models\Announcement;

#[Name('announcement-active-feed')]
#[Uri('module://announcement/active-feed')]
#[MimeType('application/json')]
#[Description('Role-filtered feed of currently active campus announcements for the authenticated caller\'s active school.')]
final class AnnouncementActiveFeedResource extends Resource
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->isModuleMcpAvailable()
            && $this->canRegisterForPersonas(admin: true, faculty: true, student: true);
    }

    public function handle(Request $request): Response
    {
        $user = $this->requireRead($request);
        $school = $this->school();

        $persona = $user->isMcpAdmin()
            ? 'admin'
            : ($user->isFaculty() ? 'faculty' : ($user->isStudentRole() ? 'student' : 'authenticated'));

        $items = Announcement::query()
            ->published()
            ->active()
            ->where(function (Builder $builder) use ($school): void {
                $builder->where('school_id', $school->id)
                    ->orWhere(function (Builder $globalBuilder): void {
                        $globalBuilder->whereNull('school_id')
                            ->where('is_global', true);
                    });
            })
            ->latest('published_at')
            ->limit(25)
            ->get()
            ->filter(static function (Announcement $item) use ($persona): bool {
                if (! $item->isActive()) {
                    return false;
                }

                $scope = (string) ($item->visibility_scope ?: 'global');
                if ($scope === 'guest_only') {
                    return $persona === 'admin';
                }

                if ($scope === 'role_based') {
                    $roles = array_map('strtolower', is_array($item->audience_roles) ? $item->audience_roles : []);
                    if ($roles !== [] && ! in_array($persona, $roles, true) && ! in_array('authenticated', $roles, true)) {
                        return false;
                    }
                }

                return true;
            })
            ->map(static fn (Announcement $item): array => [
                'id' => $item->id,
                'title' => $item->title,
                'type' => $item->type,
                'priority' => $item->priority,
                'content' => $item->content,
                'link' => $item->link,
                'published_at' => $item->published_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::text((string) json_encode([
            'school_id' => $school->id,
            'persona' => $persona,
            'count' => count($items),
            'announcements' => $items,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
