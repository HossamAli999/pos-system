@extends('layouts.app')
@section('title', __('webhook.edit_webhook'))

@section('content')
<section class="content-header">
    <h1>@lang('webhook.edit_webhook')</h1>
</section>

<section class="content">
    {!! Form::open(['url' => action([\App\Http\Controllers\WebhookController::class, 'update'], [$webhook->id]), 'method' => 'put']) !!}
    @component('components.widget', ['class' => 'box-primary'])
        @include('webhooks.partials.form', ['webhook' => $webhook])
    @endcomponent
    <div class="row">
        <div class="col-md-12 text-center">
            <button type="submit" class="btn btn-primary btn-big">@lang('messages.update')</button>
        </div>
    </div>
    {!! Form::close() !!}
</section>
@stop
