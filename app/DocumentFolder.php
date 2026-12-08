<?php

namespace App;

use App\Traits\BusinessAuditable;
use Illuminate\Database\Eloquent\Model;

class DocumentFolder extends Model
{
    use BusinessAuditable;

    protected $guarded = ['id'];

    public function parent()
    {
        return $this->belongsTo(\App\DocumentFolder::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(\App\DocumentFolder::class, 'parent_id');
    }

    public function documents()
    {
        return $this->hasMany(\App\Document::class, 'folder_id');
    }

    public function permissions()
    {
        return $this->hasMany(\App\DocumentFolderPermission::class, 'folder_id');
    }
}
