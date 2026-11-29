@extends('layouts.app')
@section('title', __('fixed_asset.add_asset'))

@section('content')

<section class="content-header">
    <h1>@lang('fixed_asset.add_asset')</h1>
</section>

<section class="content">
    {!! Form::open(['url' => action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'store']), 'method' => 'post']) !!}
    @component('components.widget', ['class' => 'box-primary'])
        @include('fixed_assets.assets.partials.form')
    @endcomponent
    <div class="row">
        <div class="col-md-12 text-center">
            <button type="submit" class="btn btn-primary btn-big">@lang('messages.save')</button>
        </div>
    </div>
    {!! Form::close() !!}
</section>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $('#fa_purchase_date').datepicker({ autoclose: true, format: 'yyyy-mm-dd', todayHighlight: true });
    });
</script>
@endsection
