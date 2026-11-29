<?php

namespace Pterodactyl\Services\Omcp;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class Appearance
{
    public const COLORS = ['primary','secondary','accent','sidebar','background','surface','text'];
    public const DEFAULTS = [
        'mode' => 'dark', 'primary' => '#8168ed', 'secondary' => '#433782', 'accent' => '#73dad3',
        'sidebar' => '#171828', 'background' => '#10111c', 'surface' => '#202337', 'text' => '#eef0ff',
        'radius' => 14, 'blur' => 12, 'opacity' => 94, 'animation' => 180, 'font' => 'system',
        'logo' => null, 'loginLogo' => null, 'favicon' => null, 'backgroundImage' => null,
        'loginVideo' => null, 'footer' => 'OMCP Panel',
    ];

    public function validateTheme(array $input): array
    {
        abort_if(count(array_diff_key($input, self::DEFAULTS)) > 0, 422, 'Unknown theme field.');
        $rules = ['mode'=>'required|in:dark,light','radius'=>'required|integer|between:0,32','blur'=>'required|integer|between:0,32',
            'opacity'=>'required|integer|between:55,100','animation'=>'required|integer|between:0,600',
            'font'=>'required|in:system,plex,serif,mono','footer'=>'nullable|string|max:100'];
        foreach (self::COLORS as $key) { $rules[$key] = ['required','regex:/\A#[0-9a-fA-F]{6}\z/']; }
        foreach (['logo','loginLogo','favicon','backgroundImage','loginVideo'] as $key) {
            $ext = $key === 'loginVideo' ? 'mp4|webm' : 'png|jpg|jpeg|webp|ico';
            $rules[$key] = ['nullable','string','max:192',"regex:~\\A/branding/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\\.(?:$ext)\\z~"];
        }
        $result = Validator::make(array_replace(self::DEFAULTS, $input), $rules)->validate();
        foreach (['radius','blur','opacity','animation'] as $key) { $result[$key] = (int) $result[$key]; }
        return $result;
    }

    public function state(): array
    {
        $row = DB::table('omcp_appearance')->where('id', 1)->first();
        return ['theme'=>array_replace(self::DEFAULTS, json_decode($row->theme ?? '{}', true) ?: []),
            'revision'=>(int) ($row->revision ?? 0), 'canRollback'=>isset($row->previous)];
    }

    public function save(int $revision, string $operation, array $input): void
    {
        DB::transaction(function () use ($revision, $operation, $input) {
            $row = DB::table('omcp_appearance')->where('id', 1)->lockForUpdate()->first();
            abort_unless((int) $row->revision === $revision, 409, 'Appearance changed. Reload to use its current revision.');
            $next = match ($operation) {
                'reset' => self::DEFAULTS,
                'rollback' => $row->previous !== null ? json_decode($row->previous, true, 32, JSON_THROW_ON_ERROR) : abort(409, 'No previous theme.'),
                'save' => $input,
                default => abort(422),
            };
            DB::table('omcp_appearance')->where('id', 1)->update(['revision'=>$revision+1,
                'previous'=>$row->theme ?? json_encode(self::DEFAULTS, JSON_THROW_ON_ERROR),
                'theme'=>json_encode($this->validateTheme($next), JSON_THROW_ON_ERROR)]);
        });
    }

    public function preferences(int $user): array
    {
        return json_decode(DB::table('omcp_user_appearance')->where('user_id', $user)->value('preferences') ?? '{}', true) ?: [];
    }

    public function setPreferences(int $user, array $data): void
    {
        $rules = ['mode'=>'nullable|in:dark,light','opacity'=>'nullable|integer|between:55,100',
            'backgroundImage'=>['nullable','string','max:192','regex:~\A/branding/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.(?:jpg|jpeg|png|webp)\z~']];
        $values = array_filter(Validator::make($data,$rules)->validate(), static fn ($v) => $v !== null);
        DB::table('omcp_user_appearance')->upsert([['user_id'=>$user,'preferences'=>json_encode($values, JSON_THROW_ON_ERROR)]], ['user_id'], ['preferences']);
    }
}
