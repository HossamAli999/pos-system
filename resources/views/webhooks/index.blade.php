@extends('layouts.app')
@section('title', __('webhook.webhooks'))

@section('content')
<section class="content-header">
    <h1>@lang('webhook.webhooks')</h1>
</section>

<section class="content">
    @component('components.widget', ['class' => 'box-primary'])
        @slot('tool')
            <div class="box-tools">
                <a href="{{action([\App\Http\Controllers\WebhookController::class, 'create'])}}" class="btn btn-primary"><i class="fa fa-plus"></i> @lang('webhook.add_webhook')</a>
            </div>
        @endslot

        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>@lang('webhook.url')</th>
                    <th>@lang('webhook.events')</th>
                    <th>@lang('webhook.is_active')</th>
                    <th>@lang('webhook.deliveries')</th>
                    <th>@lang('messages.action')</th>
                </tr>
            </thead>
            <tbody>
            @forelse($webhooks as $webhook)
                <tr>
                    <td style="word-break:break-all;">{{ $webhook->url }}</td>
                    <td>@foreach($webhook->events as $event)<code>{{ $event }}</code> @endforeach</td>
                    <td>{!! $webhook->is_active ? '<span class="label bg-green">'.__('lang_v1.yes').'</span>' : '<span class="label bg-gray">'.__('lang_v1.no').'</span>' !!}</td>
                    <td>{{ $webhook->deliveries_count }}</td>
                    <td>
                        <a href="{{action([\App\Http\Controllers\WebhookController::class, 'show'], [$webhook->id])}}" class="btn btn-xs btn-info"><i class="fa fa-eye"></i> @lang('messages.view')</a>
                        <a href="{{action([\App\Http\Controllers\WebhookController::class, 'edit'], [$webhook->id])}}" class="btn btn-xs btn-primary"><i class="fa fa-edit"></i> @lang('messages.edit')</a>
                        <button type="button" class="btn btn-xs btn-danger delete_webhook_button" data-href="{{action([\App\Http\Controllers\WebhookController::class, 'destroy'], [$webhook->id])}}"><i class="fa fa-trash"></i></button>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted">--</td></tr>
            @endforelse
            </tbody>
        </table>
    @endcomponent
</section>
@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $(document).on('click', '.delete_webhook_button', function() {
            var button = this;
            swal({ title: LANG.sure, text: "{{__('webhook.confirm_delete')}}", icon: 'warning', buttons: true, dangerMode: true }).then((ok) => {
                if (ok) {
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
        });
    });
</script>
@endsection
