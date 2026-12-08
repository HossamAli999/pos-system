@php
    $index = $index ?? '__INDEX__';
    $rule = $rule ?? null;
@endphp
<div class="row permission-rule-row" style="margin-bottom:10px;">
    <div class="col-md-4">
        {!! Form::label('', __('document.user').':') !!}
        {!! Form::select('rules['.$index.'][user_id]', $users, $rule->user_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
    </div>
    <div class="col-md-4">
        {!! Form::label('', __('document.role').':') !!}
        {!! Form::select('rules['.$index.'][role_id]', $roles, $rule->role_id ?? null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.none')]); !!}
    </div>
    <div class="col-md-3">
        {!! Form::label('', __('document.access_level').':') !!}
        {!! Form::select('rules['.$index.'][access_level]', ['view' => __('document.access_view'), 'edit' => __('document.access_edit')], $rule->access_level ?? 'view', ['class' => 'form-control']); !!}
    </div>
    <div class="col-md-1">
        <button type="button" class="btn btn-danger btn-sm remove-rule" style="margin-top:25px;"><i class="fa fa-times"></i></button>
    </div>
</div>
