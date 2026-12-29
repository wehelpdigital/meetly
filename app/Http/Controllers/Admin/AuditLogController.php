<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAction;
use App\Models\User;
use App\Support\LiveList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Admin > Audit log: every admin action, newest first, 40 a page, filtered by action, admin or account, in place
 * (LiveList, fragment "audit").
 */
class AuditLogController extends Controller
{
    public function index(Request $request): View|Response
    {
        $filters = [
            'action' => array_key_exists((string) $request->query('action'), AdminAction::LABELS) ? (string) $request->query('action') : '',
            'admin' => (int) $request->query('admin', 0),
            'q' => LiveList::search($request),
        ];

        $actions = AdminAction::query()
            ->with(['admin:id,name,email', 'target:id,name,email'])
            ->when($filters['action'] !== '', fn (Builder $query) => $query->where('action', $filters['action']))
            ->when($filters['admin'] > 0, fn (Builder $query) => $query->where('admin_id', $filters['admin']))
            ->when($filters['q'] !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('target_email', 'like', '%'.$filters['q'].'%')
                ->orWhereHas('target', fn (Builder $query) => $query->where('name', 'like', '%'.$filters['q'].'%')->orWhere('email', 'like', '%'.$filters['q'].'%'))))
            ->latest('id')
            ->paginate(40)
            ->withQueryString();

        return LiveList::respond($request, view('admin.audit', [
            'actions' => $actions,
            'filters' => $filters,
            'admins' => User::query()->whereIn('id', AdminAction::query()->whereNotNull('admin_id')->distinct()->select('admin_id'))->orderBy('name')->get(['id', 'name']),
        ]), 'audit');
    }
}
