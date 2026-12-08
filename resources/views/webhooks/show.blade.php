@extends('layouts.app')
@section('title', __('webhook.webhooks'))

@section('content')
<section class="content-header">
    <h1>@lang('webhook.webhooks') <small style="word-break:break-all;">{{ $webhook->url }}</small></h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @slot('tool')
            <div class="box-tools">
                <button type="button" class="btn btn-xs btn-default ajax_post_button" data-href="{{action([\App\Http\Controllers\WebhookController::class, 'test'], [$webhook->id])}}"><i class="fa fa-paper-plane"></i> @lang('webhook.send_test')</button>
                <a href="{{action([\App\Http\Controllers\WebhookController::class, 'edit'], [$webhook->id])}}" class="btn btn-xs btn-primary"><i class="fa fa-edit"></i> @lang('messages.edit')</a>
            </div>
        @endslot

        <table class="table">
            <tr><th style="width:200px;">@lang('webhook.events')</th><td>@foreach($webhook->events as $event)<code>{{ $event }}</code> @endforeach</td></tr>
            <tr><th>@lang('webhook.is_active')</th><td>{{ $webhook->is_active ? __('lang_v1.yes') : __('lang_v1.no') }}</td></tr>
            <tr>
                <th>@lang('webhook.secret')</th>
                <td>
                    <code id="webhook_secret" style="display:none;">{{ $webhook->secret }}</code>
                    <button type="button" class="btn btn-xs btn-default" id="show_secret">@lang('webhook.show_secret')</button>
                    <p class="help-block">@lang('webhook.secret_help')</p>
                </td>
            </tr>
        </table>
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => __('webhook.deliveries')])
        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>@lang('webhook.sent_at')</th>
                    <th>@lang('webhook.event')</th>
                    <th>@lang('webhook.response')</th>
                    <th>@lang('messages.action')</th>
                </tr>
            </thead>
            <tbody>
            @forelse($deliveries as $delivery)
                <tr>
                    <td>{{ $delivery->created_at->format('Y-m-d H:i:s') }}</td>
                    <td><code>{{ $delivery->event }}</code></td>
                    <td>
                        @if($delivery->isSuccessful())
                            <span class="label bg-green">{{ $delivery->response_status }}</span>
                        @else
                            <span class="label bg-red">{{ $delivery->response_status ?? 'ERR' }}</span>
                            <small class="text-muted">{{ \Illuminate\Support\Str::limit($delivery->error ?? $delivery->response_body, 150) }}</small>
                        @endif
                    </td>
                    <td><button type="button" class="btn btn-xs btn-default ajax_post_button" data-href="{{action([\App\Http\Controllers\WebhookController::class, 'resend'], [$delivery->id])}}">@lang('webhook.resend')</button></td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-center text-muted">@lang('webhook.no_deliveries')</td></tr>
            @endforelse
            </tbody>
        </table>
    @endcomponent
</section>
@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $('#show_secret').on('click', function() {
            $('#webhook_secret').show();
            $(this).hide();
        });

        $(document).on('click', '.ajax_post_button', function() {
            var button = $(this);
            button.prop('disabled', true);
            $.ajax({
                method: 'POST',
                url: button.data('href'),
                dataType: 'json',
                success: function(result) {
                    if (result.success == true) {
                        toastr.success(result.msg);
                    } else {
                        toastr.error(result.msg);
                    }
                    setTimeout(function() { location.reload(); }, 800);
                },
                complete: function() { button.prop('disabled', false); },
            });
        });
    });
</script>
@endsection
