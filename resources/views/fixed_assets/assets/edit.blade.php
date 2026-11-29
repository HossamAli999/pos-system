@extends('layouts.app')
@section('title', __('fixed_asset.edit_asset'))

@section('content')

<section class="content-header">
    <h1>@lang('fixed_asset.edit_asset')</h1>
</section>

<section class="content">
    {!! Form::open(['url' => action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'update'], [$asset->id]), 'method' => 'put']) !!}
    @component('components.widget', ['class' => 'box-primary'])
        @include('fixed_assets.assets.partials.form')
    @endcomponent
    <div class="row">
        <div class="col-md-12 text-center">
            <button type="submit" class="btn btn-primary btn-big">@lang('messages.update')</button>
        </div>
    </div>
    {!! Form::close() !!}
</section>

@stop
