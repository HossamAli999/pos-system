@extends('layouts.app')
@section('title', $document->title)

@section('content')

<section class="content-header">
    <h1>{{ $document->title }} <small>v{{ $document->current_version }}</small></h1>
</section>

<section class="content">
    @include('documents.partials.breadcrumbs')

    @if(!empty($document->description))
        @component('components.widget', ['class' => 'box-primary'])
            <p style="white-space:pre-line;">{{ $document->description }}</p>
        @endcomponent
    @endif

    @component('components.widget', ['class' => 'box-primary', 'title' => __('document.versions')])
        @if($can_upload)
            @slot('tool')
                <div class="box-tools">
                    <button type="button" class="btn btn-primary btn-xs" data-toggle="modal" data-target=".new_version_modal"><i class="fa fa-upload"></i> @lang('document.upload_new_version')</button>
                </div>
            @endslot
        @endif

        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>@lang('document.version')</th>
                    <th>@lang('document.file')</th>
                    <th>@lang('document.version_note')</th>
                    <th>@lang('document.size')</th>
                    <th>@lang('document.uploaded_by')</th>
                    <th>@lang('document.uploaded_at')</th>
                    <th>@lang('messages.action')</th>
                </tr>
            </thead>
            <tbody>
            @foreach($document->versions as $version)
                <tr>
                    <td>v{{ $version->version_number }}</td>
                    <td>{{ $version->original_name }}</td>
                    <td>{{ $version->note }}</td>
                    <td>{{ number_format($version->size / 1024, 1) }} KB</td>
                    <td>{{ $version->uploaded_by_user->user_full_name ?? '' }}</td>
                    <td>{{ $version->created_at->format('Y-m-d H:i') }}</td>
                    <td><a href="{{action([\App\Http\Controllers\DocumentController::class, 'download'], [$version->id])}}" class="btn btn-xs btn-info"><i class="fa fa-download"></i> @lang('document.download')</a></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endcomponent
</section>

@if($can_upload)
<div class="modal fade new_version_modal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            {!! Form::open(['url' => action([\App\Http\Controllers\DocumentController::class, 'addVersion'], [$document->id]), 'method' => 'post', 'files' => true]) !!}
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title">@lang('document.upload_new_version')</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    {!! Form::label('document_file', __('document.file').':*') !!}
                    {!! Form::file('document_file', ['required']); !!}
                </div>
                <div class="form-group">
                    {!! Form::label('note', __('document.version_note').':') !!}
                    {!! Form::text('note', null, ['class' => 'form-control', 'maxlength' => 191]); !!}
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-primary">@lang('document.upload_new_version')</button>
                <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
            </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>
@endif

@stop
