<?php

namespace App\Http\Controllers;

use App\Document;
use App\DocumentFolder;
use App\DocumentVersion;
use App\User;
use App\Utils\DocumentUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

class DocumentController extends Controller
{
    protected $documentUtil;

    public function __construct(DocumentUtil $documentUtil)
    {
        $this->documentUtil = $documentUtil;
    }

    /**
     * Browse one folder (or the root when folder_id is empty).
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $user = auth()->user();

        $folder = null;
        if (! empty($request->input('folder_id'))) {
            $folder = DocumentFolder::where('business_id', $business_id)->findOrFail($request->input('folder_id'));
        }

        if (! $this->documentUtil->canAccessFolder($user, $folder, 'view')) {
            abort(403, 'Unauthorized action.');
        }

        $subfolders = DocumentFolder::where('business_id', $business_id)
            ->where('parent_id', $folder->id ?? null)
            ->orderBy('name')
            ->get()
            ->filter(function ($child) use ($user) {
                return $this->documentUtil->canAccessFolder($user, $child, 'view');
            });

        $documents = Document::where('business_id', $business_id)
            ->where('folder_id', $folder->id ?? null)
            ->with(['latest_version', 'created_by_user'])
            ->orderBy('title')
            ->get();

        $breadcrumbs = $this->documentUtil->getBreadcrumbs($folder);
        $can_upload = $this->documentUtil->canAccessFolder($user, $folder, 'edit');

        return view('documents.index')->with(compact('folder', 'subfolders', 'documents', 'breadcrumbs', 'can_upload'));
    }

    public function storeFolder(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $parent = ! empty($request->input('parent_id'))
            ? DocumentFolder::where('business_id', $business_id)->findOrFail($request->input('parent_id'))
            : null;

        if (! $this->documentUtil->canAccessFolder(auth()->user(), $parent, 'edit')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $request->validate(['name' => 'required|max:191']);
            $this->documentUtil->createFolder($business_id, $request->input('name'), $parent->id ?? null, auth()->user()->id);
            $output = ['success' => true, 'msg' => __('document.folder_created')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return redirect()->action([\App\Http\Controllers\DocumentController::class, 'index'], ['folder_id' => $parent->id ?? null])->with('status', $output);
    }

    public function destroyFolder($folder_id)
    {
        if (! auth()->user()->can('document.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            $this->documentUtil->deleteFolder($folder_id, $business_id);
            $output = ['success' => true, 'msg' => __('document.folder_deleted')];
        } catch (\Exception $e) {
            $output = ['success' => false, 'msg' => $e->getMessage() == __('document.folder_not_empty') ? $e->getMessage() : __('messages.something_went_wrong')];
        }

        return $output;
    }

    /**
     * Upload a new document (version 1) into a folder.
     */
    public function store(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $folder = ! empty($request->input('folder_id'))
            ? DocumentFolder::where('business_id', $business_id)->findOrFail($request->input('folder_id'))
            : null;

        if (! $this->documentUtil->canAccessFolder(auth()->user(), $folder, 'edit')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $request->validate(['document_file' => 'required|file']);
            $this->documentUtil->uploadDocument(
                $business_id,
                $folder->id ?? null,
                $request->input('title'),
                $request->input('description'),
                $request->file('document_file'),
                auth()->user()->id
            );
            $output = ['success' => true, 'msg' => __('document.uploaded')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => $e->getMessage() == __('document.file_too_large') ? $e->getMessage() : __('messages.something_went_wrong')];
        }

        return redirect()->action([\App\Http\Controllers\DocumentController::class, 'index'], ['folder_id' => $folder->id ?? null])->with('status', $output);
    }

    public function show($id)
    {
        $business_id = request()->session()->get('user.business_id');
        $document = Document::where('business_id', $business_id)->with(['versions.uploaded_by_user', 'folder'])->findOrFail($id);

        if (! $this->documentUtil->canAccessFolder(auth()->user(), $document->folder, 'view')) {
            abort(403, 'Unauthorized action.');
        }

        $breadcrumbs = $this->documentUtil->getBreadcrumbs($document->folder);
        $can_upload = $this->documentUtil->canAccessFolder(auth()->user(), $document->folder, 'edit');

        return view('documents.show')->with(compact('document', 'breadcrumbs', 'can_upload'));
    }

    public function addVersion(Request $request, $id)
    {
        $business_id = $request->session()->get('user.business_id');
        $document = Document::where('business_id', $business_id)->with('folder')->findOrFail($id);

        if (! $this->documentUtil->canAccessFolder(auth()->user(), $document->folder, 'edit')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $request->validate(['document_file' => 'required|file']);
            $this->documentUtil->addVersion($document->id, $business_id, $request->file('document_file'), auth()->user()->id, $request->input('note'));
            $output = ['success' => true, 'msg' => __('document.version_added')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => $e->getMessage() == __('document.file_too_large') ? $e->getMessage() : __('messages.something_went_wrong')];
        }

        return redirect()->action([\App\Http\Controllers\DocumentController::class, 'show'], [$document->id])->with('status', $output);
    }

    public function download($version_id)
    {
        $business_id = request()->session()->get('user.business_id');
        $version = DocumentVersion::whereHas('document', function ($q) use ($business_id) {
            $q->where('business_id', $business_id);
        })->with('document.folder')->findOrFail($version_id);

        if (! $this->documentUtil->canAccessFolder(auth()->user(), $version->document->folder, 'view')) {
            abort(403, 'Unauthorized action.');
        }

        if (! Storage::disk('documents')->exists($version->file_path)) {
            abort(404);
        }

        return Storage::disk('documents')->download($version->file_path, $version->original_name);
    }

    public function destroy($id)
    {
        if (! auth()->user()->can('document.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            Document::where('business_id', $business_id)->findOrFail($id)->delete();
            $output = ['success' => true, 'msg' => __('document.deleted')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }

    public function editFolderPermissions($folder_id)
    {
        if (! auth()->user()->can('document.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $folder = DocumentFolder::where('business_id', $business_id)->with('permissions')->findOrFail($folder_id);
        $users = User::forDropdown($business_id, false);
        $roles = Role::where('business_id', $business_id)->get()->mapWithKeys(function ($role) {
            return [$role->id => str_replace('#'.$role->business_id, '', $role->name)];
        });
        $breadcrumbs = $this->documentUtil->getBreadcrumbs($folder);

        return view('documents.folder_permissions')->with(compact('folder', 'users', 'roles', 'breadcrumbs'));
    }

    public function updateFolderPermissions(Request $request, $folder_id)
    {
        if (! auth()->user()->can('document.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $this->documentUtil->setFolderPermissions($folder_id, $business_id, $request->input('rules', []));
            $output = ['success' => true, 'msg' => __('document.permissions_saved')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return redirect()->action([\App\Http\Controllers\DocumentController::class, 'editFolderPermissions'], [$folder_id])->with('status', $output);
    }
}
