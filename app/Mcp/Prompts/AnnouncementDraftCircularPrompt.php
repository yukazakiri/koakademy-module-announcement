<?php

declare(strict_types=1);

namespace Modules\Announcement\Mcp\Prompts;

use App\Mcp\Concerns\AuthorizesModuleMcpRequests;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('announcement-draft-circular-prompt')]
#[Description('Draft, preview audience impact, and safely publish a school-scoped campus announcement.')]
final class AnnouncementDraftCircularPrompt extends Prompt
{
    use AuthorizesModuleMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForModuleAdmin([
            'Create:Announcement',
            'Update:Announcement',
            'manage_announcements',
        ]);
    }

    /**
     * @return list<Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('topic', 'Announcement subject or event (e.g. class suspension, tuition deadline, enrollment open).', required: true),
            new Argument('audience', 'Intended audience (all, students, faculty, admin).', required: false),
        ];
    }

    /**
     * @return list<Response>
     */
    public function handle(Request $request): array
    {
        $user = $this->requireAdmin($request);
        $this->requireAnyPermission(
            $user,
            ['Create:Announcement', 'Update:Announcement', 'manage_announcements'],
            'You are not permitted to draft announcements.',
        );

        $topic = is_scalar($request->get('topic')) ? mb_trim((string) $request->get('topic')) : 'Campus update';
        $audience = is_scalar($request->get('audience')) ? mb_trim((string) $request->get('audience')) : 'authenticated';

        return [
            Response::text(
                "You are drafting a school-scoped campus announcement for: {$topic} (target audience: {$audience}).\n\n"
                ."1. Call `announcement-manage-tool` with `action: \"templates\"` to inspect built-in announcement templates.\n"
                ."2. Create a draft with `action: \"create\"` (drafts remain unpublished until confirmed).\n"
                ."3. Run `action: \"preview_publish\"` and present the audience scope, priority, display locations, and active window to the administrator.\n"
                .'4. Only call `action: "publish"` with `confirm: true` after explicit administrator approval.'
            )->asAssistant(),
        ];
    }
}
