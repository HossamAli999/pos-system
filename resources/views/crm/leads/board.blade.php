@extends('layouts.app')
@section('title', __('crm.board'))

@section('content')

<section class="content-header">
    <h1>@lang('crm.board')</h1>
</section>

<section class="content">
    <div class="row" style="margin-bottom:15px;">
        <div class="col-md-4">
            <select id="board_pipeline_select" class="form-control select2" style="width:100%;">
                @foreach($pipelines as $p)
                    <option value="{{ $p->id }}" {{ !empty($pipeline) && $pipeline->id == $p->id ? 'selected' : '' }}>{{ $p->name }}</option>
                @endforeach
            </select>
        </div>
    </div>

    @if(empty($pipeline))
        <div class="box box-solid">
            @include('components.empty_state', ['icon' => 'fas fa-stream', 'text' => __('crm.no_pipeline_configured')])
            <p class="text-center" style="padding-bottom: 24px;">
                <a href="{{ action([\App\Http\Controllers\Crm\PipelineController::class, 'index']) }}" class="btn btn-primary">@lang('crm.pipelines')</a>
            </p>
        </div>
    @elseif($pipeline->stages->isEmpty())
        <div class="box box-solid">
            @include('components.empty_state', ['icon' => 'fas fa-columns', 'text' => __('crm.no_stages_in_pipeline')])
            <p class="text-center" style="padding-bottom: 24px;">
                <a href="{{ action([\App\Http\Controllers\Crm\PipelineController::class, 'edit'], [$pipeline->id]) }}" class="btn btn-primary">@lang('crm.add_stages')</a>
            </p>
        </div>
    @else
        <div class="crm-board">
            @foreach($pipeline->stages as $stage)
                @php($stage_leads = $leads[$stage->id] ?? collect())
                <div class="crm-board-column" data-stage-id="{{ $stage->id }}">
                    <div class="crm-board-column__head">
                        <span>{{ $stage->name }}</span>
                        <span class="crm-board-column__count">{{ $stage_leads->count() }}</span>
                    </div>
                    <div class="crm-board-cards" data-stage-id="{{ $stage->id }}">
                        @foreach($stage_leads as $lead)
                            <div class="crm-board-card" draggable="true" data-lead-id="{{ $lead->id }}">
                                <a href="{{action([\App\Http\Controllers\Crm\LeadController::class, 'show'], [$lead->id])}}">{{ $lead->name }}</a>
                                @if($lead->company_name)<div class="text-muted">{{ $lead->company_name }}</div>@endif
                                @if($lead->expected_value)
                                    <div class="crm-board-card__value">@format_currency($lead->expected_value)</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</section>

@stop

@section('javascript')
<script type="text/javascript">
    $(document).ready(function() {
        $('#board_pipeline_select').on('change', function() {
            window.location = '{{ action([\App\Http\Controllers\Crm\LeadController::class, "board"]) }}?pipeline_id=' + $(this).val();
        });

        var dragged_lead_id = null;

        $(document).on('dragstart', '.crm-board-card', function(e) {
            dragged_lead_id = $(this).data('lead-id');
            e.originalEvent.dataTransfer.setData('text/plain', dragged_lead_id);
        });

        $(document).on('dragover', '.crm-board-cards', function(e) {
            e.preventDefault();
        });

        $(document).on('drop', '.crm-board-cards', function(e) {
            e.preventDefault();
            var $target = $(this);
            var new_stage_id = $target.data('stage-id');
            var $card = $('.crm-board-card[data-lead-id="' + dragged_lead_id + '"]');

            $target.append($card);
            $('.crm-board-column').each(function() {
                $(this).find('.crm-board-column__count').text($(this).find('.crm-board-card').length);
            });

            $.ajax({
                method: 'POST',
                url: '{{ action([\App\Http\Controllers\Crm\LeadController::class, "postMoveStage"]) }}',
                dataType: 'json',
                data: { lead_id: dragged_lead_id, stage_id: new_stage_id },
                success: function(result) {
                    if (result.success === true) {
                        toastr.success(result.msg);
                    } else {
                        toastr.error(result.msg);
                    }
                },
            });
        });
    });
</script>
@endsection
