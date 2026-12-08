<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('document_folders', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('business_id')->unsigned();
            $table->foreign('business_id', 'df_business_fk')->references('id')->on('business')->onDelete('cascade');
            $table->integer('parent_id')->unsigned()->nullable();
            $table->foreign('parent_id', 'df_parent_fk')->references('id')->on('document_folders')->onDelete('cascade');
            $table->string('name');
            $table->integer('created_by')->unsigned()->nullable();
            $table->foreign('created_by', 'df_created_by_fk')->references('id')->on('users')->onDelete('set null');
            $table->timestamps();
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('business_id')->unsigned();
            $table->foreign('business_id', 'doc_business_fk')->references('id')->on('business')->onDelete('cascade');
            $table->integer('folder_id')->unsigned()->nullable();
            $table->foreign('folder_id', 'doc_folder_fk')->references('id')->on('document_folders')->onDelete('cascade');
            $table->string('title');
            $table->text('description')->nullable();
            $table->integer('current_version')->unsigned()->default(1);
            $table->integer('created_by')->unsigned()->nullable();
            $table->foreign('created_by', 'doc_created_by_fk')->references('id')->on('users')->onDelete('set null');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('document_versions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('document_id')->unsigned();
            $table->foreign('document_id', 'dv_document_fk')->references('id')->on('documents')->onDelete('cascade');
            $table->integer('version_number')->unsigned();
            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type')->nullable();
            $table->bigInteger('size')->unsigned()->default(0);
            $table->string('note')->nullable();
            $table->integer('uploaded_by')->unsigned()->nullable();
            $table->foreign('uploaded_by', 'dv_uploaded_by_fk')->references('id')->on('users')->onDelete('set null');
            $table->timestamps();
            $table->unique(['document_id', 'version_number'], 'dv_unique');
        });

        // No rows for a folder (or any ancestor) = open to everyone with document.view.
        Schema::create('document_folder_permissions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('folder_id')->unsigned();
            $table->foreign('folder_id', 'dfp_folder_fk')->references('id')->on('document_folders')->onDelete('cascade');
            $table->integer('role_id')->unsigned()->nullable();
            $table->foreign('role_id', 'dfp_role_fk')->references('id')->on('roles')->onDelete('cascade');
            $table->integer('user_id')->unsigned()->nullable();
            $table->foreign('user_id', 'dfp_user_fk')->references('id')->on('users')->onDelete('cascade');
            $table->enum('access_level', ['view', 'edit'])->default('view');
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('document_folder_permissions');
        Schema::dropIfExists('document_versions');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('document_folders');
    }
};
