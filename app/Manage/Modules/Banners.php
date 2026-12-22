<?php

namespace App\Manage\Modules;

use App\Manage\Module;
use App\Models\Banner;
use App\Models\User;
use App\Support\ImageUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Banners extends Module
{
    public function key(): string { return 'banners'; }
    public function model(): string { return Banner::class; }
    public function permissions(): array { return ['create' => 'banners.manage', 'edit' => 'banners.manage', 'delete' => 'banners.manage']; }
    public function images(): array { return ['image_path' => ['banners', 1920]]; }

    public function rules(?Model $model, User $user): array
    {
        return [
            'image_path'    => ImageUpload::rules(required: $model === null),
            'title'         => ['nullable', 'string', 'max:191'],
            'subtitle'      => ['nullable', 'string', 'max:191'],
            'link_url'      => ['nullable', 'url:http,https', 'max:191'],
            'display_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'is_active'     => ['sometimes', 'boolean'],
        ];
    }

    public function filter(Builder $query, Request $request): void
    {
        $query->orderBy('display_order');
    }

    public function prepare(array $data, ?Model $model, User $user): array
    {
        if ($model && array_key_exists('image_path', $data) && $data['image_path'] === null) {
            unset($data['image_path']); // a banner always needs its picture
        }

        return $model ? $data : $data + ['display_order' => 0, 'is_active' => true];
    }

    public function deleting(Model $model): void
    {
        $path = $model->image_path;
        \Illuminate\Support\Facades\DB::afterCommit(fn () => ImageUpload::delete($path));
    }
}
