<?php

namespace App\Http\Controllers\Team;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\TeamChecklistItem;
use App\Models\TeamComment;
use App\Models\TeamTask;
use App\Services\Attachments\AttachmentService;
use App\Services\Team\TeamAccess;
use App\Services\Team\TeamCollaboration;
use App\Services\Team\TeamPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** A task's checklist, comments and files. Everyone who can open the space takes part; nobody else finds them. */
class TeamCollaborationController extends Controller
{
    public function __construct(private TeamAccess $access, private TeamCollaboration $work, private TeamPresenter $presenter) {}

    public function addItem(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->open($request, $task);
        $data = $request->validate(['title' => ['required', 'string', 'max:160']]);
        $this->work->addItem($request->user(), $task, $data['title']);

        return $this->detail($request, $task, $standing, 201);
    }

    public function updateItem(Request $request, TeamChecklistItem $item): JsonResponse
    {
        $standing = $this->open($request, $item->task);
        $data = $request->validate(['title' => ['sometimes', 'required', 'string', 'max:160'], 'done' => ['sometimes', 'boolean']]);
        $this->work->changeItem($request->user(), $item, $data);

        return $this->detail($request, $item->task, $standing);
    }

    public function deleteItem(Request $request, TeamChecklistItem $item): JsonResponse
    {
        $standing = $this->open($request, $item->task);
        $this->work->removeItem($request->user(), $item);

        return $this->detail($request, $item->task, $standing);
    }

    public function comment(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->open($request, $task);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        $this->work->comment($request->user(), $task, $data['body']);

        return $this->detail($request, $task, $standing, 201);
    }

    public function deleteComment(Request $request, TeamComment $comment): JsonResponse
    {
        $standing = $this->open($request, $comment->task);
        abort_unless($this->work->canRemoveComment($request->user(), $comment, $standing), 403, 'You can remove only your own comments.');
        $comment->delete();

        return $this->detail($request, $comment->task, $standing);
    }

    public function upload(Request $request, TeamTask $task): JsonResponse
    {
        $standing = $this->open($request, $task);
        $request->validate(['files' => ['required', 'array', 'min:1'], 'files.*' => ['file']]);
        $this->work->addFiles($request->user(), $task, array_values($request->file('files')));

        return $this->detail($request, $task, $standing, 201);
    }

    public function download(Request $request, Attachment $attachment, AttachmentService $files): Response
    {
        $this->access->enterTask($request->user(), $this->taskOf($attachment));
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404);
        $inline = $request->boolean('inline') && $files->isInlineSafe($attachment);

        return $disk->response($attachment->path, $attachment->original_name, [
            'Content-Type' => $attachment->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; sandbox",
        ], $inline ? 'inline' : 'attachment');
    }

    public function deleteFile(Request $request, Attachment $attachment): JsonResponse
    {
        $task = $this->taskOf($attachment);
        $standing = $this->open($request, $task);
        abort_unless($this->work->canRemoveFile($request->user(), $attachment, $standing), 403, 'You can remove only files you added.');
        $this->work->removeFile($request->user(), $task, $attachment);

        return $this->detail($request, $task, $standing);
    }

    /** A file of a project or a request is not found here, whatever its number. */
    private function taskOf(Attachment $attachment): TeamTask
    {
        abort_unless($attachment->attachable_type === TeamTask::class, 404);

        return TeamTask::query()->findOrFail($attachment->attachable_id);
    }

    /** The person may open the task and it can still be changed. */
    private function open(Request $request, TeamTask $task): string
    {
        $standing = $this->access->enterTask($request->user(), $task);
        $this->access->requireOpen($task->list);

        return $standing;
    }

    private function detail(Request $request, TeamTask $task, string $standing, int $status = 200): JsonResponse
    {
        return response()->json(['task' => $this->presenter->detail($request->user(), $task->fresh(), $standing)], $status);
    }
}
