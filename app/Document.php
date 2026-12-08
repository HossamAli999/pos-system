<?php

namespace App;

use App\Traits\BusinessAuditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Document extends Model
{
    use BusinessAuditable;
    use SoftDeletes;

    protected $guarded = ['id'];

    public function folder()
    {
        return $this->belongsTo(\App\DocumentFolder::class, 'folder_id');
    }

    public function versions()
    {
        return $this->hasMany(\App\DocumentVersion::class, 'document_id')->orderBy('version_number', 'desc');
    }

    public function latest_version()
    {
        return $this->hasOne(\App\DocumentVersion::class, 'document_id')->ofMany('version_number', 'max');
    }

    public function created_by_user()
    {
        return $this->belongsTo(\App\User::class, 'created_by');
    }
}
