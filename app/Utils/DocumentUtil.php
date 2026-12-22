<?php

namespace App\Utils;

use App\Document;
use App\DocumentFolder;
use App\DocumentFolderPermission;
use App\DocumentVersion;
use DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentUtil extends Util
{
    /**
     * A folder is restricted by the nearest folder in its chain (itself first,
     * then ancestors) that has permission rows; with none in the chain it is open
     * to anyone holding document.view (and document.upload for 'edit'). Admins and
     * document.manage holders bypass folder rules so they can always fix them.
     */
    public function canAccessFolder($user, $folder, $level = 'view')
    {
        $global_permission = $level == 'edit' ? 'document.upload' : 'document.view';
        if (! $user->can($global_permission)) {
            return false;
        }

        if (empty($folder) || $user->can('document.manage')) {
            return true;
        }

        $rules = null;
        $current = $folder;
        $seen = [];
        while (! empty($current) && ! in_array($current->id, $seen)) {
            $seen[] = $current->id;
            $folder_rules = DocumentFolderPermission::where('folder_id', $current->id)->get();
            if ($folder_rules->isNotEmpty()) {
                $rules = $folder_rules;
                break;
            }
            $current = $current->parent;
        }

        if ($rules === null) {
            return true;
        }

        $role_ids = $user->roles->pluck('id')->toArray();

        return $rules->contains(function ($rule) use ($user, $role_ids, $level) {
            $matches = (! empty($rule->user_id) && $rule->user_id == $user->id)
                || (! empty($rule->role_id) && in_array($rule->role_id, $role_ids));

            return $matches && ($level == 'view' || $rule->access_level == 'edit');
        });
    }

    public function getBreadcrumbs($folder)
    {
        $crumbs = [];
        $seen = [];
        while (! empty($folder) && ! in_array($folder->id, $seen)) {
            $seen[] = $folder->id;
            array_unshift($crumbs, $folder);
            $folder = $folder->parent;
        }

        return $crumbs;
    }

    public function createFolder($business_id, $name, $parent_id, $user_id)
    {
        if (! empty($parent_id)) {
            DocumentFolder::where('business_id', $business_id)->findOrFail($parent_id);
        }

        return DocumentFolder::create([
            'business_id' => $business_id,
            'parent_id' => ! empty($parent_id) ? $parent_id : null,
            'name' => $name,
            'created_by' => $user_id,
        ]);
    }

    /**
     * Only empty folders can be deleted, so a click never wipes a subtree of documents.
     */
    public function deleteFolder($folder_id, $business_id)
    {
        $folder = DocumentFolder::where('business_id', $business_id)->findOrFail($folder_id);

        if ($folder->children()->exists() || Document::where('folder_id', $folder->id)->exists()) {
            throw new \InvalidArgumentException(__('document.folder_not_empty'));
        }

        $folder->delete();
    }

    public function uploadDocument($business_id, $folder_id, $title, $description, $file, $user_id)
    {
        if (! empty($folder_id)) {
            DocumentFolder::where('business_id', $business_id)->findOrFail($folder_id);
        }

        $path = $this->storeFile($business_id, $file);

        try {
            return DB::transaction(function () use ($business_id, $folder_id, $title, $description, $file, $user_id, $path) {
                $document = Document::create([
                    'business_id' => $business_id,
                    'folder_id' => ! empty($folder_id) ? $folder_id : null,
                    'title' => ! empty($title) ? $title : $file->getClientOriginalName(),
                    'description' => $description,
                    'current_version' => 1,
                    'created_by' => $user_id,
                ]);

                $this->createVersionRow($document, 1, $path, $file, $user_id, null);

                return $document;
            });
        } catch (\Exception $e) {
            Storage::disk('documents')->delete($path);
            throw $e;
        }
    }

    public function addVersion($document_id, $business_id, $file, $user_id, $note = null)
    {
        $document = Document::where('business_id', $business_id)->findOrFail($document_id);
        $path = $this->storeFile($business_id, $file);

        try {
            return DB::transaction(function () use ($document, $path, $file, $user_id, $note) {
                $document = Document::lockForUpdate()->findOrFail($document->id);
                $next = $document->versions()->max('version_number') + 1;

                $version = $this->createVersionRow($document, $next, $path, $file, $user_id, $note);
                $document->current_version = $next;
                $document->save();

                return $version;
            });
        } catch (\Exception $e) {
            Storage::disk('documents')->delete($path);
            throw $e;
        }
    }

    public function setFolderPermissions($folder_id, $business_id, array $rules)
    {
        $folder = DocumentFolder::where('business_id', $business_id)->findOrFail($folder_id);
        $business_user_ids = \App\User::where('business_id', $business_id)->pluck('id')->toArray();
        $business_role_ids = \Spatie\Permission\Models\Role::where('business_id', $business_id)->pluck('id')->toArray();

        DB::transaction(function () use ($folder, $rules, $business_user_ids, $business_role_ids) {
            $folder->permissions()->delete();
            foreach ($rules as $rule) {
                $user_id = ! empty($rule['user_id']) && in_array($rule['user_id'], $business_user_ids) ? $rule['user_id'] : null;
                $role_id = ! empty($rule['role_id']) && in_array($rule['role_id'], $business_role_ids) ? $rule['role_id'] : null;
                if (empty($user_id) && empty($role_id)) {
                    continue;
                }

                DocumentFolderPermission::create([
                    'folder_id' => $folder->id,
                    'user_id' => $user_id,
                    'role_id' => $role_id,
                    'access_level' => ($rule['access_level'] ?? 'view') == 'edit' ? 'edit' : 'view',
                ]);
            }
        });
    }

    protected function storeFile($business_id, $file)
    {
        if ($file->getSize() > config('constants.document_size_limit')) {
            throw new \InvalidArgumentException(__('document.file_too_large'));
        }

        $name = Str::uuid().'.'.pathinfo(self::safeUploadName($file->getClientOriginalName()), PATHINFO_EXTENSION);
        $path = $file->storeAs((string) $business_id, $name, 'documents');
        if (empty($path)) {
            throw new \Exception(__('messages.something_went_wrong'));
        }

        return $path;
    }

    protected function createVersionRow(Document $document, $version_number, $path, $file, $user_id, $note)
    {
        return DocumentVersion::create([
            'document_id' => $document->id,
            'version_number' => $version_number,
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'size' => $file->getSize(),
            'note' => $note,
            'uploaded_by' => $user_id,
        ]);
    }
}
