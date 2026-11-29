<?php

namespace Pterodactyl\Services\Omcp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransferService
{
    public const LIMIT = 268435456;
    public const CHUNK = 1048576;
    private const SPOOL_BYTES = 536870912;
    private const SLOTS = 16; // At most 512 MiB of committed panel spool files.

    public function __construct(private JobService $jobs, private InstanceRegistry $registry)
    {
    }

    private function root(): string
    {
        $root = storage_path('app/omcp-transfers');
        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            abort(503, 'Private transfer spool unavailable.');
        }
        abort_if(is_link($root) || !is_dir($root) || (fileperms($root) & 0077), 503, 'Transfer spool must be private.');
        return $root;
    }

    private function locked(callable $callback): mixed
    {
        $root = $this->root();
        $path = $root . '/.lock';
        abort_if(is_link($path), 503, 'Unsafe transfer lock.');
        $lock = fopen($path, 'c+b');
        abort_unless($lock !== false, 503, 'Transfer lock unavailable.');
        try {
            chmod($path, 0600);
            abort_unless(flock($lock, LOCK_EX | LOCK_NB), 409, 'Transfer spool is busy; retry later.');
            return $callback($root);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function path(string $root, string $id): string
    {
        abort_unless(Str::isUuid($id), 404);
        return $root . '/' . $id . '.zip';
    }

    private function stage(string $root, $source, ?int $expectedBytes = null, ?string $expectedHash = null): array
    {
        $temp = tempnam($root, '.stage-');
        abort_unless($temp !== false, 503, 'Transfer staging unavailable.');
        try {
            chmod($temp, 0600);
            $out = fopen($temp, 'wb');
            abort_unless($out !== false, 503);
            try {
                $size = stream_copy_to_stream($source, $out, self::LIMIT + 1);
                abort_unless(is_int($size) && $size > 0 && $size <= self::LIMIT, 422, 'Transfer exceeds 256 MiB or is empty.');
                abort_unless(fflush($out) && fsync($out), 503, 'Transfer write failed.');
            } finally {
                fclose($out);
            }
            $sha = hash_file('sha256', $temp);
            abort_unless(is_string($sha) && ($expectedBytes === null || $size === $expectedBytes)
                && ($expectedHash === null || hash_equals($expectedHash, $sha)), 422, 'Transfer size or SHA-256 mismatch.');
            return [$temp, $size, $sha];
        } catch (\Throwable $e) {
            @unlink($temp);
            throw $e;
        }
    }

    private function capacity(string $root, int $reserve = self::LIMIT): void
    {
        // Count physical files too, so a crash or deleted DB row cannot bypass the limit.
        $entries = glob($root . '/*.zip') ?: [];
        $staged = glob($root . '/.stage-*') ?: [];
        $pending = DB::table('omcp_transfers')->where('state', 'pending')->count();
        $used = $pending * self::LIMIT;
        foreach (array_merge($entries, $staged) as $file) {
            $used += filesize($file) ?: 0;
        }
        abort_if($used + $reserve > self::SPOOL_BYTES, 409, 'Transfer spool byte capacity reached.');
        abort_if(count($entries) + count($staged) >= self::SLOTS || DB::table('omcp_transfers')->count() >= self::SLOTS, 409, 'Transfer spool full. Run omcp:transfers:prune after expiry.');
    }

    public function queue(int $node, string $instance, string $direction, array $extra, $source = null, string $kind = 'world'): string
    {
        abort_unless(in_array($direction, ['import', 'export'], true) && in_array($kind, ['world', 'file_tree'], true), 422);
        return $this->locked(function ($root) use ($node, $instance, $direction, $extra, $source, $kind) {
            $this->capacity($root);
            $temp = $published = null;
            try {
                $bytes = $sha = null;
                if ($direction === 'import') {
                    abort_unless(is_resource($source), 422, 'ZIP file required.');
                    [$temp, $bytes, $sha] = $this->stage($root, $source);
                    abort_if($kind === 'file_tree' && $bytes > 33554432, 422, 'File transfer exceeds 32 MiB.');
                    $extra['transfer_bytes'] = $bytes;
                    $extra['transfer_sha256'] = $sha;
                }
                return DB::transaction(function () use ($root, $node, $instance, $direction, $extra, $temp, $bytes, $sha, $kind, &$published) {
                    $id = $this->registry->dispatch($node, $instance, $kind . '_' . $direction, false, $this->jobs, $extra);
                    if ($temp !== null) {
                        $dest = $this->path($root, $id);
                        abort_unless(!file_exists($dest) && !is_link($dest) && rename($temp, $dest), 503, 'Transfer publication failed.');
                        $published = $dest;
                    }
                    DB::table('omcp_transfers')->insert([
                        'job_id' => $id, 'node_id' => $node, 'instance_id' => $instance,
                        'direction' => $direction, 'state' => $temp === null ? 'pending' : 'ready',
                        'bytes' => $bytes, 'sha256' => $sha, 'expires_at' => now()->addHour(),
                    ]);
                    return $id;
                });
            } catch (\Throwable $e) {
                if ($published !== null) {
                    @unlink($published);
                }
                throw $e;
            } finally {
                if ($temp !== null && file_exists($temp)) {
                    @unlink($temp);
                }
            }
        });
    }

    private function nodeRecord(int $node, string $credential, string $id, string $lease, string $direction): object
    {
        $action = DB::table('omcp_jobs')->where('id', $id)->where('node_id', $node)->value('action');
        abort_unless(in_array($action, ['instance.world_' . $direction, 'instance.file_tree_' . $direction], true), 403);
        $payload = $this->jobs->authorizeTransfer($node, $credential, $id, $lease, $action);
        $row = DB::table('omcp_transfers')->where('job_id', $id)->where('node_id', $node)
            ->where('direction', $direction)->where('expires_at', '>', now())->first();
        abort_unless($row && ($payload['instance_id'] ?? null) === $row->instance_id, 404);
        $row->binary_file = str_starts_with($action, 'instance.file_tree_');
        $row->expected_sha256 = $direction === 'export' ? ($payload[$row->binary_file ? 'expected' : 'backup_sha256'] ?? null) : ($payload['transfer_sha256'] ?? null);
        return $row;
    }

    public function uploadExport(int $node, string $credential, string $id, string $lease, int $size, string $sha, $source): void
    {
        $this->nodeRecord($node, $credential, $id, $lease, 'export');
        $this->locked(function ($root) use ($node, $credential, $id, $lease, $size, $sha, $source) {
            $row = $this->nodeRecord($node, $credential, $id, $lease, 'export');
            abort_unless(is_string($row->expected_sha256) && hash_equals($row->expected_sha256, $sha), 422, 'Export differs from selected backup digest.');
            abort_if($row->binary_file && $size > 33554432, 422, 'File transfer exceeds 32 MiB.');
            $dest = $this->path($root, $id);
            if ($row->state === 'ready') {
                abort_unless((int) $row->bytes === $size && hash_equals($row->sha256, $sha) && is_file($dest) && !is_link($dest)
                    && hash_equals($sha, hash_file('sha256', $dest) ?: ''), 409, 'Transfer already exists.');
                return; // Idempotent acknowledgement retry.
            }
            abort_unless($row->state === 'pending' && !file_exists($dest) && !is_link($dest), 409, 'Transfer requires reconciliation.');
            [$temp, $bytes, $digest] = $this->stage($root, $source, $size, $sha);
            try {
                $this->nodeRecord($node, $credential, $id, $lease, 'export');
                abort_unless(rename($temp, $dest), 503, 'Transfer publication failed.');
                try {
                    DB::table('omcp_transfers')->where('job_id', $id)->update(['state' => 'ready', 'bytes' => $bytes, 'sha256' => $digest]);
                } catch (\Throwable $e) {
                    @unlink($dest);
                    throw $e;
                }
            } finally {
                if (file_exists($temp)) {
                    @unlink($temp);
                }
            }
        });
    }

    private function download(object $row)
    {
        $path = $this->path($this->root(), $row->job_id);
        abort_unless($row->state === 'ready' && is_file($path) && !is_link($path) && filesize($path) === (int) $row->bytes
            && hash_equals($row->sha256, hash_file('sha256', $path) ?: ''), 409, 'Transfer not ready or corrupt.');
        $binary = !empty($row->binary_file);
        return response()->download($path, $binary ? 'omcp-file-' . $row->job_id . '.bin' : 'omcp-world-' . $row->job_id . '.zip', [
            'Content-Type' => $binary ? 'application/octet-stream' : 'application/zip', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'X-OMCP-SHA256' => $row->sha256,
        ]);
    }

    public function downloadImport(int $node, string $credential, string $id, string $lease)
    {
        return $this->download($this->nodeRecord($node, $credential, $id, $lease, 'import'));
    }

    public function downloadExport(int $node, string $instance, string $id, string $kind = 'world')
    {
        $row = DB::table('omcp_transfers as t')->join('omcp_jobs as j', 'j.id', '=', 't.job_id')
            ->where('t.job_id', $id)->where('t.node_id', $node)->where('t.instance_id', $instance)
            ->where('t.direction', 'export')->where('t.expires_at', '>', now())
            ->where('j.state', 'succeeded')->where('j.action', 'instance.' . $kind . '_export')->select('t.*')->first();
        abort_unless($row, 404);
        $row->binary_file = $kind === 'file_tree';
        return $this->download($row);
    }

    public function beginUpload(int $actor, int $node, string $instance, string $world, int $size, array $hashes): array
    {
        abort_unless($size > 0 && $size <= self::LIMIT && array_is_list($hashes) && count($hashes) === (int) ceil($size / self::CHUNK), 422);
        $manifest = hash('sha256', implode('', $hashes));
        return $this->locked(function ($root) use ($actor, $node, $instance, $world, $size, $hashes, $manifest) {
            $this->pruneUploads($root);
            $row = DB::table('omcp_uploads')->where('actor_id', $actor)->where('node_id', $node)->where('instance_id', $instance)
                ->where('world', $world)->where('bytes', $size)->where('manifest_hash', $manifest)->first();
            if ($row) {
                return ['id' => $row->id, 'offset' => (int) $row->received, 'job' => $row->job_id];
            }
            $open = DB::table('omcp_uploads')->whereNull('job_id');
            abort_if((clone $open)->count() >= self::SLOTS || (clone $open)->sum('bytes') + $size > self::SPOOL_BYTES, 409, 'Upload staging is full.');
            $id = (string) Str::uuid();
            DB::table('omcp_uploads')->insert(['id' => $id, 'actor_id' => $actor, 'node_id' => $node, 'instance_id' => $instance,
                'world' => $world, 'bytes' => $size, 'hashes' => json_encode($hashes, JSON_THROW_ON_ERROR), 'manifest_hash' => $manifest, 'expires_at' => now()->addHours(2)]);
            return ['id' => $id, 'offset' => 0, 'job' => null];
        });
    }

    private function uploadRow(int $actor, int $node, string $instance, string $id): object
    {
        abort_unless(Str::isUuid($id), 404);
        $row = DB::table('omcp_uploads')->where('id', $id)->where('actor_id', $actor)->where('node_id', $node)
            ->where('instance_id', $instance)->where('expires_at', '>', now())->first();
        abort_unless($row, 404);
        return $row;
    }

    public function appendChunk(int $actor, int $node, string $instance, string $id, int $offset, string $bytes): int
    {
        return $this->locked(function ($root) use ($actor, $node, $instance, $id, $offset, $bytes) {
            $row = $this->uploadRow($actor, $node, $instance, $id);
            $received = (int) $row->received;
            abort_unless(!$row->job_id && $offset >= 0 && $offset < (int) $row->bytes && $offset % self::CHUNK === 0 && $offset <= $received, 409);
            $hashes = json_decode($row->hashes, true, 512, JSON_THROW_ON_ERROR);
            abort_unless(strlen($bytes) === min(self::CHUNK, (int) $row->bytes - $offset)
                && hash_equals($hashes[intdiv($offset, self::CHUNK)], hash('sha256', $bytes)), 422, 'Chunk integrity mismatch.');
            if ($offset < $received) { return $received; }
            $path = $root . '/.upload-' . $id;
            abort_if(is_link($path), 409);
            $file = fopen($path, 'c+b');
            abort_unless($file, 503);
            try {
                chmod($path, 0600);
                $stat = fstat($file);
                abort_unless($stat && $stat['nlink'] === 1 && ($stat['mode'] & 0170000) === 0100000 && $stat['size'] >= $received, 409);
                abort_unless(ftruncate($file, $received) && fseek($file, $received) === 0 && fwrite($file, $bytes) === strlen($bytes)
                    && fflush($file) && fsync($file), 503, 'Chunk write failed.');
            } finally { fclose($file); }
            $received += strlen($bytes);
            DB::table('omcp_uploads')->where('id', $id)->update(['received' => $received]);
            return $received;
        });
    }

    public function finishUpload(int $actor, int $node, string $instance, string $id): string
    {
        return $this->locked(function ($root) use ($actor, $node, $instance, $id) {
            $row = $this->uploadRow($actor, $node, $instance, $id);
            if ($row->job_id) { return $row->job_id; }
            $size = (int) $row->bytes;
            abort_unless((int) $row->received === $size, 409, 'Upload incomplete.');
            $this->capacity($root, $size);
            $part = $root . '/.upload-' . $id;
            abort_unless(!is_link($part) && is_file($part) && filesize($part) === $size, 409);
            $hash = hash_init('sha256');
            $file = fopen($part, 'rb');
            abort_unless($file, 503);
            try {
                foreach (json_decode($row->hashes, true, 512, JSON_THROW_ON_ERROR) as $expected) {
                    $chunk = stream_get_contents($file, self::CHUNK);
                    abort_unless(is_string($chunk) && hash_equals($expected, hash('sha256', $chunk)), 422, 'Stored chunk integrity mismatch.');
                    hash_update($hash, $chunk);
                }
            } finally { fclose($file); }
            $sha = hash_final($hash);
            $dest = null;
            try {
                $job = DB::transaction(function () use ($node, $instance, $row, $id, $size, $sha, $root, $part, &$dest) {
                    $job = $this->registry->dispatch($node, $instance, 'world_import', false, $this->jobs,
                        ['world' => $row->world, 'transfer_sha256' => $sha, 'transfer_bytes' => $size]);
                    $path = $this->path($root, $job);
                    abort_unless(link($part, $path), 503, 'Unable to publish uploaded world.');
                    $dest = $path;
                    DB::table('omcp_transfers')->insert(['job_id' => $job, 'node_id' => $node, 'instance_id' => $instance, 'direction' => 'import',
                        'state' => 'ready', 'bytes' => $size, 'sha256' => $sha, 'expires_at' => now()->addHour()]);
                    DB::table('omcp_uploads')->where('id', $id)->update(['job_id' => $job]);
                    return $job;
                });
            } catch (\Throwable $error) {
                if ($dest !== null) { @unlink($dest); }
                throw $error;
            }
            @unlink($part);
            return $job;
        });
    }

    public function cancelUpload(int $actor, int $node, string $instance, string $id): void
    {
        $this->locked(function ($root) use ($actor, $node, $instance, $id) {
            $row = $this->uploadRow($actor, $node, $instance, $id);
            abort_if($row->job_id, 409, 'Import already queued.');
            $part = $root . '/.upload-' . $id;
            abort_if(file_exists($part) && !unlink($part), 503);
            DB::table('omcp_uploads')->where('id', $id)->delete();
        });
    }

    private function pruneUploads(string $root): void
    {
        foreach (DB::table('omcp_uploads')->where('expires_at', '<=', now())->pluck('id') as $id) {
            $part = $root . '/.upload-' . $id;
            if (!file_exists($part) || @unlink($part)) { DB::table('omcp_uploads')->where('id', $id)->delete(); }
        }
    }

    public function prune(): int
    {
        return $this->locked(function ($root) {
            $this->pruneUploads($root);
            $count = 0;
            foreach (DB::table('omcp_transfers')->where('expires_at', '<=', now())->get() as $row) {
                $path = $this->path($root, $row->job_id);
                if ((is_file($path) || is_link($path)) && !@unlink($path)) {
                    continue;
                }
                DB::table('omcp_transfers')->where('job_id', $row->job_id)->delete();
                ++$count;
            }
            foreach (array_merge(glob($root . '/*.zip') ?: [], glob($root . '/.stage-*') ?: []) as $file) {
                if (is_link($file) || !is_file($file) || filemtime($file) > time() - 3600) {
                    continue;
                }
                $id = basename($file, '.zip');
                if (str_starts_with(basename($file), '.stage-') || (Str::isUuid($id) && !DB::table('omcp_transfers')->where('job_id', $id)->exists())) {
                    @unlink($file);
                }
            }
            return $count;
        });
    }
}
