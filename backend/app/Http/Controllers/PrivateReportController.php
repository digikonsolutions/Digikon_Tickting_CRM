<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\PrivateReport;
use App\Models\PrivateReportFile;
use App\Models\PrivateReportMessage;
use App\Models\User;
use App\Notifications\PrivateReportNotice;
use App\Services\Attachments\AttachmentService;
use App\Services\EmployeeDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Confidential reports. Two people can reach one: the employee who wrote it and the administrator it was sent to.
 * Everyone else, other administrators included, gets a 404, so even the existence of a report stays private.
 */
class PrivateReportController extends Controller
{
    /* ------------------------------------------------------------- employee */

    public function options(): JsonResponse
    {
        return response()->json([
            'recipients' => $this->admins()->orderBy('name')->get(['id', 'name'])->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name])->values(),
            'categories' => collect(PrivateReport::CATEGORIES)->map(fn (string $label, string $key): array => ['value' => $key, 'label' => $label])->values(),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->listing(PrivateReport::query()->where('user_id', $request->user()->id), forAdmin: false);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recipient_id' => ['required', 'integer'],
            'category' => ['required', Rule::in(array_keys(PrivateReport::CATEGORIES))],
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'body' => ['required', 'string', 'min:10', 'max:5000'],
            'hide_name' => ['sometimes', 'boolean'],
        ]);
        $recipient = $this->admins()->find($data['recipient_id']);
        if ($recipient === null) {
            throw ValidationException::withMessages(['recipient_id' => 'Choose an administrator from the list.']);
        }

        $files = $this->checkedFiles($request);

        $report = DB::transaction(function () use ($request, $data, $recipient, $files): PrivateReport {
            $report = PrivateReport::create([
                'user_id' => $request->user()->id, 'recipient_id' => $recipient->id, 'category' => $data['category'],
                'subject' => $data['subject'], 'hide_name' => (bool) ($data['hide_name'] ?? false),
            ]);
            PrivateReportMessage::create(['private_report_id' => $report->id, 'body' => $data['body']]);
            $this->storeFiles($report, $files, fromAdmin: false);

            return $report;
        });
        $this->tell($recipient, 'There is a new private report', "/admin/private-reports/{$report->id}");

        return response()->json(['report' => $this->detail($report->fresh(), forAdmin: false)], 201);
    }

    public function showMine(Request $request, int $report): JsonResponse
    {
        return response()->json(['report' => $this->detail($this->own($request, $report), forAdmin: false)]);
    }

    public function replyMine(Request $request, int $report): JsonResponse
    {
        $row = $this->own($request, $report);
        $this->addMessage($request, $row, fromAdmin: false);
        if ($row->status !== 'new') {
            $row->update(['status' => 'reviewing']); // an answer, or something new on a closed report, needs reading again
        }
        if ($row->recipient?->is_active) {
            $this->tell($row->recipient, 'There is a new message in a private report', "/admin/private-reports/{$row->id}");
        }

        return response()->json(['report' => $this->detail($row->fresh(), forAdmin: false)], 201);
    }

    /* --------------------------------------------------------------- admin */

    public function inbox(Request $request): JsonResponse
    {
        return $this->listing(PrivateReport::query()->where('recipient_id', $request->user()->id), forAdmin: true);
    }

    public function show(Request $request, int $report): JsonResponse
    {
        $row = $this->received($request, $report);
        DB::table('private_report_views')->insert(['private_report_id' => $row->id, 'user_id' => $request->user()->id, 'created_at' => now()]);

        return response()->json(['report' => $this->detail($row, forAdmin: true)]);
    }

    public function reply(Request $request, int $report): JsonResponse
    {
        $row = $this->received($request, $report);
        $this->addMessage($request, $row, fromAdmin: true);
        if ($row->status === 'new') {
            $row->update(['status' => 'reviewing']);
        }
        $this->tellReporter($row, 'There is a reply to your private report');

        return response()->json(['report' => $this->detail($row->fresh(), forAdmin: true)], 201);
    }

    public function update(Request $request, int $report): JsonResponse
    {
        $row = $this->received($request, $report);
        $data = $request->validate(['status' => ['required', Rule::in(PrivateReport::STATUSES)]]);
        if ($data['status'] !== $row->status) {
            $row->update($data);
            $this->tellReporter($row, 'Your private report has a new status');
        }

        return response()->json(['report' => $this->detail($row->fresh(), forAdmin: true)]);
    }

    /* ---------------------------------------------------------------- files */

    public function downloadMine(Request $request, int $report, int $file): Response
    {
        return $this->send($this->own($request, $report), $file, forAdmin: false);
    }

    public function download(Request $request, int $report, int $file): Response
    {
        $row = $this->received($request, $report);
        // Opening a file is opening the report.
        DB::table('private_report_views')->insert(['private_report_id' => $row->id, 'user_id' => $request->user()->id, 'created_at' => now()]);

        return $this->send($row, $file, forAdmin: true);
    }

    private function send(PrivateReport $report, int $fileId, bool $forAdmin): Response
    {
        $file = PrivateReportFile::query()->where('private_report_id', $report->id)->findOrFail($fileId);
        $disk = Storage::disk($file->disk);
        abort_unless($disk->exists($file->path), 404);
        $content = Crypt::decryptString($disk->get($file->path));

        return response()->streamDownload(fn () => print $content, $this->fileName($report, $file, $forAdmin), [
            'Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** With the name hidden, the reader never sees the writer's own file names, which often contain a person's name. */
    private function fileName(PrivateReport $report, PrivateReportFile $file, bool $forAdmin): string
    {
        if (! $forAdmin || ! $report->hide_name || $file->from_admin) {
            return $file->original_name;
        }

        return "attachment-{$file->id}.".strtolower(pathinfo($file->original_name, PATHINFO_EXTENSION));
    }

    /** @return list<UploadedFile> */
    private function checkedFiles(Request $request): array
    {
        $request->validate(['files' => ['sometimes', 'array', 'max:3'], 'files.*' => ['file']]);
        $files = array_values($request->file('files', []));
        foreach ($files as $file) {
            if ($problem = app(EmployeeDocumentService::class)->problem($file)) {
                throw ValidationException::withMessages(['files' => $problem]);
            }
        }

        return $files;
    }

    /** @param list<UploadedFile> $files */
    private function storeFiles(PrivateReport $report, array $files, bool $fromAdmin): void
    {
        $attachments = app(AttachmentService::class);
        $disk = $attachments->disk();
        foreach ($files as $file) {
            // A random name in one folder: the path says nothing about who wrote it.
            $path = 'private-reports/'.Str::uuid();
            abort_unless(Storage::disk($disk)->put($path, Crypt::encryptString((string) file_get_contents($file->getRealPath()))), 500, 'The file could not be stored.');
            PrivateReportFile::create([
                'private_report_id' => $report->id, 'from_admin' => $fromAdmin, 'disk' => $disk, 'path' => $path,
                'original_name' => AttachmentService::sanitizeName((string) $file->getClientOriginalName()),
                'mime' => $attachments->detectMime((string) $file->getRealPath()), 'size' => (int) $file->getSize(),
            ]);
        }
    }

    /* -------------------------------------------------------------- helpers */

    private function admins()
    {
        return User::query()->where('role', Role::Admin->value)->where('is_active', true);
    }

    private function own(Request $request, int $id): PrivateReport
    {
        return PrivateReport::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function received(Request $request, int $id): PrivateReport
    {
        return PrivateReport::query()->where('recipient_id', $request->user()->id)->findOrFail($id);
    }

    private function addMessage(Request $request, PrivateReport $report, bool $fromAdmin): void
    {
        $data = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']]);
        $files = $this->checkedFiles($request);
        if (PrivateReportFile::query()->where('private_report_id', $report->id)->count() + count($files) > 15) {
            throw ValidationException::withMessages(['files' => 'This report already has too many files.']);
        }
        PrivateReportMessage::create(['private_report_id' => $report->id, 'from_admin' => $fromAdmin, 'body' => $data['body']]);
        $this->storeFiles($report, $files, $fromAdmin);
        $report->touch();
    }

    private function listing($query, bool $forAdmin): JsonResponse
    {
        $rows = $query->with(['reporter:id,name', 'recipient:id,name'])->orderByRaw("case when status = 'closed' then 1 else 0 end")->orderByDesc('updated_at')->orderByDesc('id')->limit(200)->get();

        return response()->json(['reports' => $rows->map(fn (PrivateReport $r): array => $this->summary($r, $forAdmin))->values()]);
    }

    /** @return array<string, mixed> */
    private function summary(PrivateReport $report, bool $forAdmin): array
    {
        $hidden = $forAdmin && $report->hide_name;

        return [
            'id' => $report->id, 'subject' => $report->subject, 'category' => $report->category,
            'category_label' => PrivateReport::CATEGORIES[$report->category] ?? $report->category,
            'status' => $report->status, 'hide_name' => $report->hide_name,
            // With the name hidden the administrator gets no name and no account id.
            'from' => $hidden || $report->reporter === null ? null : ['id' => $report->reporter->id, 'name' => $report->reporter->name],
            'to' => $report->recipient ? ['id' => $report->recipient->id, 'name' => $report->recipient->name] : null,
            'created_at' => $report->created_at?->toIso8601String(), 'updated_at' => $report->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(PrivateReport $report, bool $forAdmin): array
    {
        $report->load(['reporter:id,name', 'recipient:id,name', 'messages']);

        return $this->summary($report, $forAdmin) + [
            'files' => PrivateReportFile::query()->where('private_report_id', $report->id)->orderBy('id')->get()->map(fn (PrivateReportFile $f): array => [
                'id' => $f->id, 'name' => $this->fileName($report, $f, $forAdmin), 'size_bytes' => $f->size, 'from_admin' => $f->from_admin,
            ])->values(),
            'messages' => $report->messages->map(fn (PrivateReportMessage $m): array => [
                'id' => $m->id, 'from_admin' => $m->from_admin, 'body' => $m->body, 'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
        ];
    }

    private function tellReporter(PrivateReport $report, string $title): void
    {
        if ($report->reporter !== null) {
            $this->tell($report->reporter, $title, "/my-work/private-reports/{$report->id}");
        }
    }

    private function tell(User $user, string $title, string $path): void
    {
        rescue(fn () => $user->notifyNow(new PrivateReportNotice([
            'title' => $title, 'body' => 'Open it to read it. Nothing from the report is included in this message.',
            'url_path' => $path, 'action_text' => 'Open private report',
        ])));
    }
}
