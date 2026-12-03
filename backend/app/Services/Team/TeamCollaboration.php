<?php

namespace App\Services\Team;

use App\Enums\Role;
use App\Models\Attachment;
use App\Models\TeamChecklistItem;
use App\Models\TeamComment;
use App\Models\TeamSpace;
use App\Models\TeamTask;
use App\Models\User;
use App\Services\Attachments\AttachmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Working together on a task: its checklist, its comments with mentions, and its files. */
class TeamCollaboration
{
    public const MAX_CHECKLIST = 50;

    public function __construct(private TeamAccess $access, private TeamTasks $tasks, private AttachmentService $files) {}

    /* ---- checklist ---- */

    public function addItem(User $actor, TeamTask $task, string $title): void
    {
        if ($task->checklist()->count() >= self::MAX_CHECKLIST) {
            throw ValidationException::withMessages(['title' => 'A checklist holds at most '.self::MAX_CHECKLIST.' items.']);
        }
        $task->checklist()->create(['title' => $title]);
        $this->record($actor, $task, 'checklist_added', ['field' => 'Checklist', 'to' => $title]);
    }

    /** @param array{title?: string, done?: bool} $data */
    public function changeItem(User $actor, TeamChecklistItem $item, array $data): void
    {
        if (isset($data['title'])) {
            $item->title = $data['title'];
        }
        if (array_key_exists('done', $data)) {
            $item->is_done = (bool) $data['done'];
        }
        $ticked = $item->isDirty('is_done');
        $item->save();
        if ($ticked) {
            $this->record($actor, $item->task, $item->is_done ? 'checklist_done' : 'checklist_reopened', ['field' => 'Checklist', 'to' => $item->title]);
        }
    }

    public function removeItem(User $actor, TeamChecklistItem $item): void
    {
        $item->delete();
        $this->record($actor, $item->task, 'checklist_removed', ['field' => 'Checklist', 'from' => $item->title]);
    }

    /* ---- comments ---- */

    /** Everyone who can open the space, so everyone who can be mentioned. @return Collection<int, User> */
    public function mentionable(TeamSpace $space): Collection
    {
        $members = $space->members()->where('users.is_active', true)->get();
        $admins = User::query()->where('role', Role::Admin->value)->where('is_active', true)->get();

        return $members->concat($admins)->unique('id')->sortBy('name')->values();
    }

    public function comment(User $actor, TeamTask $task, string $body): TeamComment
    {
        $comment = $task->comments()->create(['user_id' => $actor->id, 'body' => $body]);
        $task->loadMissing('list.space');
        $this->tasks->tell($actor, $task, $this->mentioned($body, $this->mentionable($task->list->space)), 'You were mentioned on a task', "{$actor->name} mentioned you on \"{$task->title}\": ".Str::limit($body, 140));

        return $comment;
    }

    public function canRemoveComment(User $user, TeamComment $comment, string $standing): bool
    {
        return $comment->user_id === $user->id || $this->access->leads($standing);
    }

    /**
     * Who is written as "@Full Name" in the text. Longer names are taken first, so "@Mo Khan" does not also reach "Mo".
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, User>
     */
    private function mentioned(string $body, Collection $people): Collection
    {
        $found = collect();
        foreach ($people->sortByDesc(fn (User $person): int => mb_strlen($person->name))->groupBy('name') as $name => $sameName) {
            $pattern = '/@'.preg_quote((string) $name, '/').'(?![\p{L}\p{N}])/iu';
            if (preg_match($pattern, $body) === 1) {
                $found = $found->concat($sameName);
                $body = (string) preg_replace($pattern, ' ', $body);
            }
        }

        return $found;
    }

    /* ---- files ---- */

    /** @param list<mixed> $uploads */
    public function addFiles(User $actor, TeamTask $task, array $uploads): void
    {
        $perUpload = (int) config('attachments.max_files_per_upload');
        $perTask = (int) config('attachments.max_files_per_ticket');
        if (count($uploads) > $perUpload) {
            throw ValidationException::withMessages(['files' => "You can upload at most {$perUpload} files at a time."]);
        }
        if ($task->files()->count() + count($uploads) > $perTask) {
            throw ValidationException::withMessages(['files' => "A task can hold at most {$perTask} files."]);
        }
        foreach ($uploads as $upload) {
            $problem = $upload instanceof UploadedFile ? $this->files->problem($upload) : 'Invalid upload.';
            if ($problem !== null) {
                throw ValidationException::withMessages(['files' => $problem]);
            }
        }

        $stored = [];
        try {
            DB::transaction(function () use ($actor, $task, $uploads, &$stored): void {
                foreach ($uploads as $upload) {
                    $stored[] = $row = $this->store($actor, $task, $upload);
                    $this->record($actor, $task, 'file_added', ['field' => 'File', 'to' => $row->original_name]);
                }
            });
        } catch (\Throwable $exception) {
            foreach ($stored as $row) {
                Storage::disk($row->disk)->delete($row->path);
            }
            throw $exception;
        }
    }

    public function canRemoveFile(User $user, Attachment $file, string $standing): bool
    {
        return $file->uploaded_by === $user->id || $this->access->leads($standing);
    }

    /** Soft delete: the file stays on disk until a retention job removes it. */
    public function removeFile(User $actor, TeamTask $task, Attachment $file): void
    {
        $file->delete();
        $this->record($actor, $task, 'file_removed', ['field' => 'File', 'from' => $file->original_name]);
    }

    private function store(User $actor, TeamTask $task, UploadedFile $upload): Attachment
    {
        $extension = strtolower(pathinfo((string) $upload->getClientOriginalName(), PATHINFO_EXTENSION));
        $disk = $this->files->disk();
        // Random name in a per-task folder: the person's filename never touches the filesystem.
        $path = Storage::disk($disk)->putFileAs("team-tasks/{$task->id}", $upload, (string) Str::uuid().'.'.$extension);
        if ($path === false) {
            throw new \RuntimeException('The file could not be stored.');
        }

        return $task->files()->create([
            'uploaded_by' => $actor->id,
            'uploader_name' => $actor->name,
            'original_name' => AttachmentService::sanitizeName((string) $upload->getClientOriginalName()),
            'path' => $path,
            'disk' => $disk,
            'mime' => $this->files->detectMime($upload->getRealPath()),
            'size' => (int) $upload->getSize(),
            'sha256' => hash_file('sha256', $upload->getRealPath()),
        ]);
    }

    /** @param array<string, string> $change */
    private function record(User $actor, TeamTask $task, string $action, array $change): void
    {
        $task->events()->create(['user_id' => $actor->id, 'action' => $action, 'changes' => [$change]]);
    }
}
