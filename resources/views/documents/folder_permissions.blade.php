@extends('layouts.app')
@section('title', __('document.folder_permissions'))

@section('content')

<section class="content-header">
    <h1>@lang('document.folder_permissions') <small>{{ $folder->name }}</small></h1>
</section>

<section class="content">
    @include('documents.partials.breadcrumbs')

    {!! Form::open(['url' => action([\App\Http\Controllers\DocumentController::class, 'updateFolderPermissions'], [$folder->id]), 'method' => 'post']) !!}
    @component('components.widget', ['class' => 'box-primary'])
        @slot('tool')
            <div class="box-tools">
                <button type="button" id="add_rule" class="btn btn-primary btn-xs"><i class="fa fa-plus"></i> @lang('document.add_rule')</button>
            </div>
        @endslot

        <p class="help-block">@lang('document.permissions_help')</p>

        <div id="rules_container">
            @foreach($folder->permissions as $index => $rule)
                @include('documents.partials.permission_row', ['index' => $index, 'rule' => $rule])
            @endforeach
        </div>
    @endcomponent

    <div class="row">
        <div class="col-md-12 text-center">
            <button type="submit" class="btn btn-primary btn-big">@lang('messages.save')</button>
        </div>
    </div>
    {!! Form::close() !!}
</section>

{{-- a <template>: table rows survive in it, and its fields are neither shown, submitted nor set up by select2 --}}
<template id="rule_row_template">
    @include('documents.partials.permission_row', ['index' => '__INDEX__', 'rule' => null])
</template>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        var rule_index = {{ $folder->permissions->count() }};

        function initRow($row) {
            $row.find('select.select2').select2({ width: '100%' });
        }

        $('#rules_container .permission-rule-row').each(function() { initRow($(this)); });

        $('#add_rule').on('click', function() {
            var $row = $($('#rule_row_template').html().split('__INDEX__').join(rule_index));
            $('#rules_container').append($row);
            initRow($row);
            rule_index++;
        });

        $(document).on('click', '.remove-rule', function() {
            $(this).closest('.permission-rule-row').remove();
        });
    });
</script>
@endsection
