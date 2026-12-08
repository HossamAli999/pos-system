@extends('layouts.app')
@section('title', __('webhook.add_webhook'))

@section('content')
<section class="content-header">
    <h1>@lang('webhook.add_webhook')</h1>
</section>

<section class="content">
    {!! Form::open(['url' => action([\App\Http\Controllers\WebhookController::class, 'store']), 'method' => 'post']) !!}
    @component('components.widget', ['class' => 'box-primary'])
        @include('webhooks.partials.form')
    @endcomponent
    <div class="row">
        <div class="col-md-12 text-center">
            <button type="submit" class="btn btn-primary btn-big">@lang('messages.save')</button>
        </div>
    </div>
    {!! Form::close() !!}
</section>
@stop
