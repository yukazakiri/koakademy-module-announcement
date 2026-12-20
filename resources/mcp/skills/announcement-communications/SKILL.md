---
name: announcement-communications
description: Role-scoped workflow for reading active campus announcements and safely drafting, previewing, and publishing school announcements via MCP.
---

# Announcement MCP Workflow

1. **All personas (Admin, Faculty, Student):** Read `module://announcement/active-feed` or call `announcement-list-active-tool` to retrieve published, active announcements filtered to the active school and caller's audience role.
2. **Administrators:** Use `announcement-manage-tool` (`action: "templates"`, `"list"`, `"get"`, `"create"`, `"update"`, `"preview_publish"`, `"publish"`, `"archive"`, `"delete"`).
3. **Preview before publish:** Always create a draft first, call `preview_publish`, show the exact visibility scope and priority, and wait for explicit confirmation (`confirm: true`) before publishing or deleting.
4. **Link hygiene:** Only relative `/` paths or valid `http://`/`https://` URLs are allowed.
