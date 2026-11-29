<?php

namespace Pterodactyl\Services\Omcp;

use Illuminate\Support\Facades\Validator;
use ZipArchive;

class PackageVerifier
{
    public const ID = '/\A[a-z][a-z0-9-]{0,31}\.[a-z][a-z0-9-]{0,47}\z/';
    public const VERSION = '/\A(?:0|[1-9]\d{0,5})\.(?:0|[1-9]\d{0,5})\.(?:0|[1-9]\d{0,5})\z/';
    public const LINKS = ['dashboard'=>'/', 'account'=>'/account', 'activity'=>'/account/activity', 'ssh-keys'=>'/account/ssh'];

    public function __construct(private Appearance $appearance) {}

    private function key(string $id): ?string
    {
        $keys = json_decode((string) config('omcp.marketplace_keys'), true);
        $value = is_array($keys) ? ($keys[explode('.', $id, 2)[0]] ?? null) : null;
        $key = is_string($value) ? base64_decode($value, true) : false;
        return is_string($key) && strlen($key) === 32 ? $key : null;
    }

    public function trusted(string $id, string $fingerprint): bool
    {
        $key = $this->key($id);
        return $key !== null && hash_equals($fingerprint, hash('sha256', $key));
    }

    private function object(string $raw): array
    {
        $data = json_decode($raw, true, 16);
        abort_unless(is_array($data) && str_starts_with(ltrim($raw), '{'), 422, 'Expected a JSON object.');
        return $data;
    }

    public function inspect(string $path): array
    {
        abort_unless(class_exists(ZipArchive::class) && function_exists('sodium_crypto_sign_verify_detached'), 503, 'ZIP and Sodium support are required.');
        abort_if(filesize($path) > 131072, 422, 'Package exceeds 128 KiB.');
        $zip = new ZipArchive();
        abort_unless($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 422, 'Invalid ZIP.');
        try {
            abort_unless($zip->numFiles === 3, 422, 'Expected exactly three files.');
            $files = [];
            $limits = ['manifest.json'=>16384,'manifest.sig'=>128,'payload.json'=>65536];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $name = $entry['name'] ?? '';
                abort_unless(isset($limits[$name]) && !isset($files[$name]) && $entry['size'] > 0 && $entry['size'] <= $limits[$name], 422, 'Invalid archive entry.');
                abort_unless($zip->getExternalAttributesIndex($i, $os, $attr), 422, 'Unreadable entry attributes.');
                abort_if($os === ZipArchive::OPSYS_UNIX && !in_array(($attr >> 16) & 0170000, [0,0100000], true), 422, 'Expected regular files.');
                $raw = $zip->getFromIndex($i, $limits[$name] + 1);
                abort_unless(is_string($raw) && strlen($raw) === $entry['size'], 422, 'Incomplete entry.');
                $files[$name] = $raw;
            }
        } finally {
            $zip->close();
        }

        $raw = $files['manifest.json'];
        $m = $this->object($raw);
        $fields = ['id','version','api','kind','name','description','permissions','requires','sha256'];
        abort_if(count(array_diff_key($m, array_flip($fields))) > 0, 422, 'Unsupported manifest field.');
        Validator::make($m, [
            'id'=>['required','string','regex:'.self::ID], 'version'=>['required','string','regex:'.self::VERSION],
            'kind'=>'required|in:theme,extension', 'name'=>'required|string|max:80', 'description'=>'required|string|max:400',
            'permissions'=>'required|array|size:1','requires'=>'present|array|max:12','sha256'=>['required','string','regex:/\A[0-9a-f]{64}\z/'],
        ])->validate();
        abort_unless(($m['api'] ?? null) === 1, 422, 'Unsupported OMCP extension API.');
        $permission = $m['kind'] === 'theme' ? 'appearance.theme' : 'dashboard.links';
        abort_unless($m['permissions'] === [$permission], 422, 'Unsupported permission set.');
        foreach ($m['requires'] as $id => $version) {
            abort_unless(is_string($id) && $id !== $m['id'] && preg_match(self::ID, $id) && is_string($version) && preg_match(self::VERSION, $version), 422, 'Invalid dependency.');
        }
        $key = $this->key($m['id']);
        $signature = base64_decode(trim($files['manifest.sig']), true);
        abort_unless($key !== null && is_string($signature) && strlen($signature) === 64 && sodium_crypto_sign_verify_detached($signature, $raw, $key), 422, 'Untrusted publisher or invalid signature.');
        abort_unless(hash_equals($m['sha256'], hash('sha256', $files['payload.json'])), 422, 'Payload checksum mismatch.');
        $payload = $this->object($files['payload.json']);
        if ($m['kind'] === 'theme') {
            $payload = $this->appearance->validateTheme($payload);
        } else {
            abort_unless(array_keys($payload) === ['links'] && is_array($payload['links']) && array_is_list($payload['links']) && count($payload['links']) >= 1 && count($payload['links']) <= 6, 422, 'Expected one to six dashboard links.');
            foreach ($payload['links'] as $link) {
                abort_unless(is_array($link) && count($link) === 2 && is_string($link['label'] ?? null) && trim($link['label']) !== '' && mb_strlen($link['label']) <= 64 && is_string($link['target'] ?? null) && isset(self::LINKS[$link['target']]), 422, 'Invalid dashboard link.');
            }
        }
        return ['manifest'=>$m, 'payload'=>$payload, 'digest'=>hash('sha256',$raw), 'fingerprint'=>hash('sha256',$key)];
    }
}
