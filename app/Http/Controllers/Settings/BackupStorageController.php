<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\BackupStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * The buckets backups go to. Each one is tried before it is saved.
 */
class BackupStorageController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('settings/backup-storage', [
            'storages' => BackupStorage::query()->withCount('plans')->orderBy('name')->get()
                ->map(fn (BackupStorage $storage) => [
                    'id' => $storage->id,
                    'name' => $storage->name,
                    'endpoint' => $storage->endpoint,
                    'region' => $storage->region,
                    'bucket' => $storage->bucket,
                    'path_prefix' => $storage->path_prefix,
                    'path_style' => $storage->path_style,
                    // Only the start, to tell keys apart.
                    'access_key_hint' => substr((string) $storage->access_key, 0, 4).'…',
                    'plans_count' => $storage->plans_count,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $storage = new BackupStorage($this->validated($request, null));
        $this->tryOut($storage);
        $storage->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => "Connected to {$storage->bucket} and saved."]);

        return back();
    }

    public function update(Request $request, BackupStorage $storage): RedirectResponse
    {
        $storage->fill($this->validated($request, $storage));
        $this->tryOut($storage);
        $storage->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Connected and saved.']);

        return back();
    }

    public function destroy(BackupStorage $storage): RedirectResponse
    {
        if ($storage->plans()->exists()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Backup plans still use this storage. Move or remove them first.']);

            return back();
        }

        $storage->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => "Removed {$storage->name}. The files already in the bucket stay there."]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?BackupStorage $storage): array
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'endpoint' => ['required', 'url', 'max:500'],
            'region' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'bucket' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9][a-z0-9.-]+[a-z0-9]$/'],
            'path_prefix' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._\/-]*$/'],
            // Left blank when editing, to keep the saved keys.
            'access_key' => [$storage === null ? 'required' : 'nullable', 'string', 'max:200'],
            'secret_key' => [$storage === null ? 'required' : 'nullable', 'string', 'max:200'],
            'path_style' => ['boolean'],
        ], [
            'region.regex' => 'Use the region\'s code, such as us-east-1, or auto for Cloudflare R2.',
            'bucket.regex' => 'Bucket names use lowercase letters, numbers, dots and dashes.',
        ]);

        foreach (['access_key', 'secret_key'] as $key) {
            if (($input[$key] ?? null) === null || $input[$key] === '') {
                unset($input[$key]);
            }
        }

        return [...$input, 'path_style' => $request->boolean('path_style')];
    }

    private function tryOut(BackupStorage $storage): void
    {
        try {
            $storage->client()->test();
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['endpoint' => $e->getMessage()]);
        }
    }
}
