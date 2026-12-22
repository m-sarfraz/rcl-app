<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Http\Controllers\Controller;
use App\Manage\ManageService;
use App\Manage\Module;
use App\Manage\Registry;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Generic list / show / create / update / delete for every Manage module.
 * The route supplies the module key; the route's permission middleware has
 * already checked the action. Writes return the saved record, including
 * its new `updated_at` for the next stale-edit check.
 */
class ManageController extends Controller
{
    public function __construct(private readonly ManageService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $module = $this->module($request);
        $query = ($module->model())::query()->with($module->with());
        $module->filter($query, $request);

        $page = $query->paginate(min(max($request->integer('per_page', 30), 1), 100));

        return ApiResponse::success(
            collect($page->items())->map(fn (Model $m) => $module->present($m))->all(),
            null, 200,
            ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]
        );
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $module = $this->module($request);

        return ApiResponse::success($module->present($this->find($module, $id)->load($module->with())));
    }

    public function store(Request $request): JsonResponse
    {
        $module = $this->module($request);
        $model = $this->service->create($module, $this->input($request), $request->user());

        return ApiResponse::created($module->present($model), __('api.created'));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $module = $this->module($request);
        $model = $this->service->update($module, $this->find($module, $id), $this->input($request), $request->user());

        return ApiResponse::success($module->present($model), __('api.saved'));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $module = $this->module($request);
        $this->service->delete($module, $this->find($module, $id), $request->user());

        return ApiResponse::success(null, __('api.deleted'));
    }

    private function module(Request $request): Module
    {
        return Registry::get((string) $request->route('module'));
    }

    private function find(Module $module, string $id): Model
    {
        abort_unless(ctype_digit($id), 404);

        return ($module->model())::query()->findOrFail((int) $id);
    }

    /** Form fields plus uploaded files (multipart PATCH arrives as POST + _method). */
    private function input(Request $request): array
    {
        return array_replace_recursive($request->except(['_method']), $request->allFiles());
    }
}
