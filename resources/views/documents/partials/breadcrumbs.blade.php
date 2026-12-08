<ol class="breadcrumb" style="background:transparent; padding-left:0; margin-bottom:10px;">
    <li><a href="{{action([\App\Http\Controllers\DocumentController::class, 'index'])}}"><i class="fa fa-folder-open"></i> @lang('document.home')</a></li>
    @foreach($breadcrumbs as $crumb)
        <li><a href="{{action([\App\Http\Controllers\DocumentController::class, 'index'], ['folder_id' => $crumb->id])}}">{{ $crumb->name }}</a></li>
    @endforeach
</ol>
