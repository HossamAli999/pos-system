@extends('layouts.app')
@section('title', __('document.document_library'))

@section('content')

<section class="content-header">
    <h1>@lang('document.document_library')</h1>
</section>

<section class="content">
    @include('documents.partials.breadcrumbs')

    @component('components.widget', ['class' => 'box-primary'])
        @if($can_upload)
            @slot('tool')
                <div class="box-tools">
                    <button type="button" class="btn btn-default btn-sm" data-toggle="modal" data-target=".new_folder_modal"><i class="fa fa-folder"></i> @lang('document.new_folder')</button>
                    <button type="button" class="btn btn-primary btn-sm" data-toggle="modal" data-target=".upload_document_modal"><i class="fa fa-upload"></i> @lang('document.upload_document')</button>
                    @if(!empty($folder) && auth()->user()->can('document.manage'))
                        <a href="{{action([\App\Http\Controllers\DocumentController::class, 'editFolderPermissions'], [$folder->id])}}" class="btn btn-default btn-sm"><i class="fa fa-lock"></i> @lang('document.access')</a>
                    @endif
                </div>
            @endslot
        @endif

        <table class="table table-hover">
            <thead>
                <tr>
                    <th>@lang('document.title')</th>
                    <th>@lang('document.version')</th>
                    <th>@lang('document.size')</th>
                    <th>@lang('document.uploaded_at')</th>
                    <th>@lang('messages.action')</th>
                </tr>
            </thead>
            <tbody>
            @foreach($subfolders as $subfolder)
                <tr>
                    <td><a href="{{action([\App\Http\Controllers\DocumentController::class, 'index'], ['folder_id' => $subfolder->id])}}"><i class="fa fa-folder text-yellow"></i> {{ $subfolder->name }}</a></td>
                    <td></td>
                    <td></td>
                    <td>{{ $subfolder->created_at->format('Y-m-d') }}</td>
                    <td>
                        @can('document.manage')
                            <button type="button" class="btn btn-xs btn-danger delete_folder_button" data-href="{{action([\App\Http\Controllers\DocumentController::class, 'destroyFolder'], [$subfolder->id])}}"><i class="fa fa-trash"></i></button>
                        @endcan
                    </td>
                </tr>
            @endforeach
            @foreach($documents as $document)
                <tr>
                    <td><a href="{{action([\App\Http\Controllers\DocumentController::class, 'show'], [$document->id])}}"><i class="fa fa-file-alt"></i> {{ $document->title }}</a></td>
                    <td>v{{ $document->current_version }}</td>
                    <td>{{ !empty($document->latest_version) ? number_format($document->latest_version->size / 1024, 1).' KB' : '' }}</td>
                    <td>{{ !empty($document->latest_version) ? $document->latest_version->created_at->format('Y-m-d H:i') : '' }}</td>
                    <td>
                        @if(!empty($document->latest_version))
                            <a href="{{action([\App\Http\Controllers\DocumentController::class, 'download'], [$document->latest_version->id])}}" class="btn btn-xs btn-info"><i class="fa fa-download"></i> @lang('document.download')</a>
                        @endif
                        @can('document.manage')
                            <button type="button" class="btn btn-xs btn-danger delete_document_button" data-href="{{action([\App\Http\Controllers\DocumentController::class, 'destroy'], [$document->id])}}"><i class="fa fa-trash"></i></button>
                        @endcan
                    </td>
                </tr>
            @endforeach
            @if($subfolders->isEmpty() && $documents->isEmpty())
                <tr><td colspan="5" class="text-center text-muted">@lang('document.empty_folder')</td></tr>
            @endif
            </tbody>
        </table>
    @endcomponent
</section>

@if($can_upload)
<div class="modal fade new_folder_modal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            {!! Form::open(['url' => action([\App\Http\Controllers\DocumentController::class, 'storeFolder']), 'method' => 'post']) !!}
            {!! Form::hidden('parent_id', $folder->id ?? null) !!}
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title">@lang('document.new_folder')</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    {!! Form::label('name', __('document.folder_name').':*') !!}
                    {!! Form::text('name', null, ['class' => 'form-control', 'required', 'maxlength' => 191]); !!}
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-primary">@lang('messages.save')</button>
                <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
            </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>

<div class="modal fade upload_document_modal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            {!! Form::open(['url' => action([\App\Http\Controllers\DocumentController::class, 'store']), 'method' => 'post', 'files' => true]) !!}
            {!! Form::hidden('folder_id', $folder->id ?? null) !!}
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title">@lang('document.upload_document')</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    {!! Form::label('document_file', __('document.file').':*') !!}
                    {!! Form::file('document_file', ['required']); !!}
                </div>
                <div class="form-group">
                    {!! Form::label('title', __('document.title').':') !!}
                    {!! Form::text('title', null, ['class' => 'form-control', 'maxlength' => 191]); !!}
                    <p class="help-block">@lang('document.title_help')</p>
                </div>
                <div class="form-group">
                    {!! Form::label('description', __('document.description').':') !!}
                    {!! Form::textarea('description', null, ['class' => 'form-control', 'rows' => 3]); !!}
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-primary">@lang('document.upload_document')</button>
                <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
            </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>
@endif

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        function confirmDelete(button, text) {
            swal({ title: LANG.sure, text: text, icon: 'warning', buttons: true, dangerMode: true }).then((willDelete) => {
                if (willDelete) {
                    $.ajax({
                        method: 'DELETE',
                        url: $(button).data('href'),
                        dataType: 'json',
                        success: function(result) {
                            if (result.success == true) {
                                toastr.success(result.msg);
                                setTimeout(function() { location.reload(); }, 1000);
                            } else {
                                toastr.error(result.msg);
                            }
                        },
                    });
                }
            });
        }

        $(document).on('click', '.delete_folder_button', function() {
            confirmDelete(this, "{{__('document.confirm_delete_folder')}}");
        });
        $(document).on('click', '.delete_document_button', function() {
            confirmDelete(this, "{{__('document.confirm_delete_document')}}");
        });
    });
</script>
@endsection
