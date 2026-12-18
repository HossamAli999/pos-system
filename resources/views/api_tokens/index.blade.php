@extends('layouts.app')
@section('title', __('api_token.api_tokens'))

@section('content')

<section class="content-header">
    <h1>@lang('api_token.api_tokens')</h1>
</section>

<section class="content">
    @if(session('new_api_token'))
        <div class="alert alert-warning">
            <p><strong>@lang('api_token.copy_now')</strong></p>
            <textarea class="form-control" rows="4" readonly onclick="this.select();" style="font-family:monospace; word-break:break-all;">{{ session('new_api_token') }}</textarea>
        </div>
    @endif

    @component('components.widget', ['class' => 'box-primary', 'title' => __('api_token.create_token')])
        {!! Form::open(['url' => action([\App\Http\Controllers\ApiTokenController::class, 'store']), 'method' => 'post']) !!}
        <div class="row">
            <div class="col-md-6">
                <div class="form-group">
                    {!! Form::label('name', __('api_token.token_name').':*') !!}
                    {!! Form::text('name', null, ['class' => 'form-control', 'required', 'maxlength' => 191]); !!}
                    <p class="help-block">@lang('api_token.token_name_help')</p>
                </div>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary" style="margin-top:25px;">@lang('api_token.create_token')</button>
            </div>
        </div>
        <p class="help-block">@lang('api_token.usage_help', ['url' => url('/api/v1')])</p>
        {!! Form::close() !!}
    @endcomponent

    @component('components.widget', ['class' => 'box-primary'])
        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>@lang('api_token.token_name')</th>
                    <th>@lang('api_token.created_at')</th>
                    <th>@lang('api_token.expires_at')</th>
                    <th>@lang('messages.action')</th>
                </tr>
            </thead>
            <tbody>
            @forelse($tokens as $token)
                <tr>
                    <td>{{ $token->name }}</td>
                    <td>{{ $token->created_at->format('Y-m-d H:i') }}</td>
                    <td>{{ !empty($token->expires_at) ? $token->expires_at->format('Y-m-d') : '--' }}</td>
                    <td><button type="button" class="btn btn-xs btn-danger revoke_token_button" data-href="{{action([\App\Http\Controllers\ApiTokenController::class, 'destroy'], [$token->id])}}">@lang('api_token.revoke')</button></td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-center text-muted">@lang('api_token.no_tokens')</td></tr>
            @endforelse
            </tbody>
        </table>
    @endcomponent

    @component('components.widget', ['class' => 'box-default', 'title' => __('api_token.endpoints')])
        <pre style="white-space:pre-wrap;">GET  /api/v1/products?search=&amp;active=1&amp;per_page=25
GET  /api/v1/products/{id}            (includes stock per permitted location)
GET  /api/v1/contacts?type=customer|supplier&amp;search=
GET  /api/v1/contacts/{id}
POST /api/v1/contacts                 (type, name, mobile, email, ...)
GET  /api/v1/sells?start_date=&amp;end_date=&amp;location_id=&amp;payment_status=&amp;contact_id=
GET  /api/v1/sells/{id}               (includes lines and payments)</pre>
    @endcomponent
</section>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $(document).on('click', '.revoke_token_button', function() {
            var button = this;
            swal({ title: LANG.sure, text: "{{__('api_token.confirm_revoke')}}", icon: 'warning', buttons: true, dangerMode: true }).then((ok) => {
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
