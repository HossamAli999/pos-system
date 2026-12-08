@php $webhook = $webhook ?? null; @endphp
<div class="form-group">
    {!! Form::label('url', __('webhook.url').':*') !!}
    {!! Form::url('url', $webhook->url ?? null, ['class' => 'form-control', 'required', 'maxlength' => 2048, 'placeholder' => 'https://example.com/webhooks/pos']); !!}
</div>
<div class="form-group">
    {!! Form::label('', __('webhook.events').':*') !!}
    @foreach($events as $key => $label)
        <div class="checkbox">
            <label>
                {!! Form::checkbox('events[]', $key, !empty($webhook) && in_array($key, $webhook->events ?? []), ['class' => 'input-icheck']); !!}
                {{ $label }} <code>{{ $key }}</code>
            </label>
        </div>
    @endforeach
</div>
@if(!empty($webhook))
    <div class="checkbox">
        <label>{!! Form::checkbox('is_active', 1, $webhook->is_active, ['class' => 'input-icheck']); !!} @lang('webhook.is_active')</label>
    </div>
    <div class="checkbox">
        <label>{!! Form::checkbox('regenerate_secret', 1, false, ['class' => 'input-icheck']); !!} @lang('webhook.regenerate_secret')</label>
    </div>
@endif
