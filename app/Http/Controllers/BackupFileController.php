<?php

namespace App\Http\Controllers;

use App\Backups\BackupDeleter;
use App\Backups\BackupRestorer;
use App\Enums\ServerStatus;
use App\Models\Backup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * One backup run: downloading, restoring and removing its files.
 */
class BackupFileController extends Controller
{
    /** Download links last long enough to start a large download, not to be passed around. */
    public const DOWNLOAD_LINK_SECONDS = 600;

    public function download(Backup $backup, int $file): Response
    {
        abort_unless($backup->status === Backup::SUCCEEDED, 409, 'This backup did not finish.');
        $entry = $backup->files[$file] ?? abort(404);

        return Inertia::location($backup->plan->storage->client()->presign('GET', $entry['key'], self::DOWNLOAD_LINK_SECONDS));
    }

    /**
     * Restore one file over what is on the server now. Typing its name confirms.
     */
    public function restore(Request $request, Backup $backup, int $file, BackupRestorer $restorer): RedirectResponse
    {
        abort_unless($backup->status === Backup::SUCCEEDED, 409, 'Only a finished backup can be restored.');
        abort_unless($backup->server?->status === ServerStatus::Active, 409, 'The server is not ready.');
        $entry = $backup->files[$file] ?? abort(404);

        $request->validate(
            ['confirm_name' => ['required', 'string', 'in:'.$entry['name']]],
            ['confirm_name.in' => 'Type the name exactly to confirm.'],
        );

        try {
            $task = $restorer->restore($backup, $file, $request->user());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['confirm_name' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$task->name}. Follow it in Activity."]);

        return back();
    }

    public function destroy(Backup $backup, BackupDeleter $deleter): RedirectResponse
    {
        abort_if($backup->status === Backup::RUNNING, 409, 'Wait until the backup has finished.');

        try {
            $deleter->delete($backup, throw: true);
        } catch (RuntimeException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Could not remove it from storage: '.$e->getMessage()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Backup removed.']);

        return back();
    }
}
