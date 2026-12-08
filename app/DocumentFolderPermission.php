<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class DocumentFolderPermission extends Model
{
    protected $guarded = ['id'];

    public function folder()
    {
        return $this->belongsTo(\App\DocumentFolder::class, 'folder_id');
    }

    public function role()
    {
        return $this->belongsTo(\Spatie\Permission\Models\Role::class, 'role_id');
    }

    public function user()
    {
        return $this->belongsTo(\App\User::class, 'user_id');
    }
}
