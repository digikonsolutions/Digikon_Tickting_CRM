<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\EmployeeRequest;
use App\Models\EmployeeRequestFile;
use App\Models\EmployeeRequestMessage;
use App\Services\Attachments\AttachmentService;
use App\Services\EmployeeDocumentService;
use App\Services\RequestDesk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The request desk. An employee reaches only their own requests; administrators reach all of them. Agencies and
 * clients have no route here at all.
 */
class EmployeeRequestController extends Controller
{
    public function __construct(private RequestDesk $desk, private EmployeeDocumentService $documents, private AttachmentService $attachments) {}

    /* ------------------------------------------------------------- employee */

    public function options(): JsonResponse
    {
        return response()->json([
            'types' => collect((array) config('requests.types'))->map(fn (array $type, string $key): array => ['value' => $key, ...$type])->values(),
            'max_files' => (int) config('requests.max_files', 3),
            'reply_working_days' => (int) config('requests.reply_working_days', 2),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->listing(EmployeeRequest::query()->where('user_id', $request->user()->id));
    }

    public function store(Request $request): JsonResponse
    {
        $types = (array) config('requests.types');
        $type = (string) $request->input('type');
        $dates = $types[$type]['dates'] ?? 'none';
        $amount = (bool) ($types[$type]['amount'] ?? false);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys($types))],
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'details' => ['required', 'string', 'min:5', 'max:5000'],
            'date_from' => $dates === 'none' ? ['exclude'] : ['required', 'date_format:Y-m-d'],
            'date_to' => $dates === 'range' ? ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'] : ['exclude'],
            'amount' => $amount ? ['required', 'numeric', 'min:1', 'max:100000000'] : ['exclude'],
        ]);
        $files = $this->checkedFiles($request);
        $employee = $request->user();

        $row = DB::transaction(function () use ($data, $employee, $files): EmployeeRequest {
            $row = EmployeeRequest::create([
                ...$data, 'user_id' => $employee->id, 'assignee_id' => $this->desk->nextAssignee()?->id,
                'status' => 'open', 'due_at' => $this->desk->dueAt($employee),
            ]);
            $this->storeFiles($row, $files, $employee->id);

            return $row;
        });
        $this->desk->tellAdmin($row, 'New employee request');

        return response()->json(['request' => $this->detail($row->fresh())], 201);
    }

    public function showMine(Request $request, int $id): JsonResponse
    {
        return response()->json(['request' => $this->detail($this->own($request, $id))]);
    }

    public function replyMine(Request $request, int $id): JsonResponse
    {
        $row = $this->own($request, $id);
        $this->assertNotClosed($row);
        $this->addMessage($request, $row, fromAdmin: false);
        // The answer that was asked for puts the request back with the administrator, with a new reply date.
        if ($row->status === 'needs_info') {
            $row->update(['status' => 'open', 'due_at' => $this->desk->dueAt($request->user()), 'reminded_at' => null]);
        }
        $this->desk->tellAdmin($row, 'A request has a new message');

        return response()->json(['request' => $this->detail($row->fresh())], 201);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $row = $this->own($request, $id);
        if (! in_array($row->status, ['open', 'needs_info'], true)) {
            throw ValidationException::withMessages(['status' => 'Only a request that is still waiting can be withdrawn.']);
        }
        $row->update(['status' => 'cancelled', 'decided_at' => now()]);
        $this->desk->tellAdmin($row, 'A request was withdrawn');

        return response()->json(['request' => $this->detail($row->fresh())]);
    }

    /* --------------------------------------------------------------- admin */

    public function inbox(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in([...EmployeeRequest::STATUSES, 'waiting', 'all'])],
            'type' => ['sometimes', Rule::in(array_keys((array) config('requests.types')))],
            'mine' => ['sometimes', 'boolean'],
        ]);
        $status = $filters['status'] ?? 'waiting';
        $query = EmployeeRequest::query()
            ->when($status === 'waiting', fn ($q) => $q->whereNotIn('status', EmployeeRequest::CLOSED))
            ->when(! in_array($status, ['waiting', 'all'], true), fn ($q) => $q->where('status', $status))
            ->when($filters['type'] ?? null, fn ($q, string $type) => $q->where('type', $type))
            ->when($request->boolean('mine'), fn ($q) => $q->where('assignee_id', $request->user()->id));

        return $this->listing($query, ['admins' => $this->desk->admins()->orderBy('name')->get(['id', 'name'])->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name])->values()]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json([
            'request' => $this->detail(EmployeeRequest::query()->findOrFail($id)),
            'admins' => $this->desk->admins()->orderBy('name')->get(['id', 'name'])->map(fn ($u): array => ['id' => $u->id, 'name' => $u->name])->values(),
        ]);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $row = EmployeeRequest::query()->findOrFail($id);
        $this->assertNotClosed($row);
        $this->addMessage($request, $row, fromAdmin: true);
        $this->desk->tellEmployee($row, 'There is a reply to your request');

        return response()->json(['request' => $this->detail($row->fresh())], 201);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $row = EmployeeRequest::query()->findOrFail($id);
        $data = $request->validate([
            'status' => ['required', Rule::in(EmployeeRequest::MOVES[$row->status] ?? [])],
            // Asking for more or refusing has to say why.
            'note' => ['nullable', 'required_if:status,needs_info,refused', 'string', 'min:2', 'max:5000'],
        ], ['status.in' => 'The request cannot be moved to that status.', 'note.required_if' => 'Say why, or what you need.']);

        DB::transaction(function () use ($row, $data, $request): void {
            if (! empty($data['note'])) {
                EmployeeRequestMessage::create(['employee_request_id' => $row->id, 'user_id' => $request->user()->id, 'from_admin' => true, 'body' => $data['note']]);
            }
            // A reply is no longer awaited from the company once it answered.
            $row->update(['status' => $data['status'], 'decided_by' => $request->user()->id, 'decided_at' => now(), 'due_at' => null]);
        });
        $words = ['needs_info' => 'More information is needed', 'approved' => 'Your request was approved', 'refused' => 'Your request was refused', 'done' => 'Your request is done'];
        $this->desk->tellEmployee($row, $words[$data['status']]);

        return response()->json(['request' => $this->detail($row->fresh())]);
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $row = EmployeeRequest::query()->findOrFail($id);
        $this->assertNotClosed($row);
        $data = $request->validate(['assignee_id' => ['required', 'integer']]);
        $admin = $this->desk->admins()->find($data['assignee_id']);
        if ($admin === null) {
            throw ValidationException::withMessages(['assignee_id' => 'Choose an active administrator.']);
        }
        $row->update(['assignee_id' => $admin->id]);
        if ($admin->id !== $request->user()->id) {
            $this->desk->tellAdmin($row->fresh(), 'A request was given to you');
        }

        return response()->json(['request' => $this->detail($row->fresh())]);
    }

    /* ---------------------------------------------------------------- files */

    /** The writer of the request and administrators; anyone else gets a 404. */
    public function download(Request $request, int $id, int $file): Response
    {
        $user = $request->user();
        $row = $user->role === Role::Admin ? EmployeeRequest::query()->findOrFail($id) : $this->own($request, $id);
        $stored = $row->files()->whereKey($file)->firstOrFail();
        $disk = Storage::disk($stored->disk);
        abort_unless($disk->exists($stored->path), 404);

        return $disk->response($stored->path, $stored->original_name, [
            'Content-Type' => $stored->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'attachment');
    }

    /* -------------------------------------------------------------- helpers */

    private function own(Request $request, int $id): EmployeeRequest
    {
        return EmployeeRequest::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function assertNotClosed(EmployeeRequest $row): void
    {
        if ($row->isClosed()) {
            throw ValidationException::withMessages(['body' => 'This request is closed. Send a new one if something is still needed.']);
        }
    }

    /** @return list<UploadedFile> */
    private function checkedFiles(Request $request): array
    {
        $request->validate(['files' => ['sometimes', 'array', 'max:'.(int) config('requests.max_files', 3)], 'files.*' => ['file']]);
        $files = array_values($request->file('files', []));
        foreach ($files as $file) {
            if ($problem = $this->documents->problem($file)) {
                throw ValidationException::withMessages(['files' => $problem]);
            }
        }

        return $files;
    }

    /** @param list<UploadedFile> $files */
    private function storeFiles(EmployeeRequest $row, array $files, int $uploader): void
    {
        $disk = $this->attachments->disk();
        foreach ($files as $file) {
            $extension = strtolower(pathinfo((string) $file->getClientOriginalName(), PATHINFO_EXTENSION));
            // Under the employee's own folder, so deleting the employee removes the files too.
            $path = Storage::disk($disk)->putFileAs("employees/{$row->user_id}/requests", $file, Str::uuid().'.'.$extension);
            abort_if($path === false, 500, 'The file could not be stored.');
            EmployeeRequestFile::create([
                'employee_request_id' => $row->id, 'uploaded_by' => $uploader, 'disk' => $disk, 'path' => $path,
                'original_name' => AttachmentService::sanitizeName((string) $file->getClientOriginalName()),
                'mime' => $this->attachments->detectMime((string) $file->getRealPath()), 'size' => (int) $file->getSize(),
            ]);
        }
    }

    private function addMessage(Request $request, EmployeeRequest $row, bool $fromAdmin): void
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']]);
        $files = $this->checkedFiles($request);
        if ($row->files()->count() + count($files) > 20) {
            throw ValidationException::withMessages(['files' => 'This request already has too many files.']);
        }
        EmployeeRequestMessage::create(['employee_request_id' => $row->id, 'user_id' => $request->user()->id, 'from_admin' => $fromAdmin, 'body' => $data['body']]);
        $this->storeFiles($row, $files, $request->user()->id);
        $row->touch();
    }

    private function listing($query, array $extra = []): JsonResponse
    {
        $rows = $query->with(['user:id,name', 'assignee:id,name'])
            ->orderByRaw("case when status in ('refused','done','cancelled') then 1 else 0 end")
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(200)->get();

        return response()->json(['requests' => $rows->map(fn (EmployeeRequest $r): array => $this->summary($r))->values(), ...$extra]);
    }

    /** @return array<string, mixed> */
    private function summary(EmployeeRequest $row): array
    {
        return [
            'id' => $row->id, 'type' => $row->type, 'type_label' => config("requests.types.{$row->type}.label", $row->type),
            'subject' => $row->subject, 'status' => $row->status,
            'employee' => $row->user ? ['id' => $row->user->id, 'name' => $row->user->name] : null,
            'assignee' => $row->assignee ? ['id' => $row->assignee->id, 'name' => $row->assignee->name] : null,
            'date_from' => $row->date_from?->toDateString(), 'date_to' => $row->date_to?->toDateString(), 'amount' => $row->amount,
            'due_at' => $row->due_at?->toIso8601String(), 'overdue' => $row->status === 'open' && $row->due_at !== null && $row->due_at->isPast(),
            'created_at' => $row->created_at?->toIso8601String(), 'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(EmployeeRequest $row): array
    {
        $row->load(['user:id,name', 'assignee:id,name', 'messages.user:id,name', 'files']);

        return $this->summary($row) + [
            'details' => $row->details,
            'moves' => EmployeeRequest::MOVES[$row->status] ?? [],
            'messages' => $row->messages->map(fn (EmployeeRequestMessage $m): array => [
                'id' => $m->id, 'from_admin' => $m->from_admin, 'author' => $m->user?->name, 'body' => $m->body, 'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
            'files' => $row->files->map(fn (EmployeeRequestFile $f): array => ['id' => $f->id, 'name' => $f->original_name, 'size_bytes' => $f->size])->values(),
        ];
    }
}
