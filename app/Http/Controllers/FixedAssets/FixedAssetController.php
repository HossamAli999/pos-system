<?php

namespace App\Http\Controllers\FixedAssets;

use App\BusinessLocation;
use App\ChartOfAccount;
use App\FixedAsset;
use App\FixedAssetCategory;
use App\Http\Controllers\Controller;
use App\Utils\FixedAssetUtil;
use App\Utils\Util;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class FixedAssetController extends Controller
{
    protected $fixedAssetUtil;

    protected $commonUtil;

    public function __construct(FixedAssetUtil $fixedAssetUtil, Util $commonUtil)
    {
        $this->fixedAssetUtil = $fixedAssetUtil;
        $this->commonUtil = $commonUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (! auth()->user()->can('fixed_asset.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        if (request()->ajax()) {
            $permitted = auth()->user()->permitted_locations($business_id);
            $assets = FixedAsset::where('fixed_assets.business_id', $business_id)
                ->when($permitted !== 'all', function ($q) use ($permitted) {
                    $q->where(function ($w) use ($permitted) {
                        $w->whereNull('fixed_assets.location_id')->orWhereIn('fixed_assets.location_id', $permitted);
                    });
                })
                ->leftjoin('fixed_asset_categories as c', 'fixed_assets.fixed_asset_category_id', '=', 'c.id')
                ->select([
                    'fixed_assets.id', 'fixed_assets.name', 'fixed_assets.code', 'c.name as category_name',
                    'fixed_assets.purchase_cost', 'fixed_assets.accumulated_depreciation', 'fixed_assets.status',
                ]);

            return DataTables::of($assets)
                ->editColumn('status', function ($row) {
                    return $row->status == 'active' ? '<span class="label bg-green">'.__('fixed_asset.status_active').'</span>' : '<span class="label bg-gray">'.__('fixed_asset.status_disposed').'</span>';
                })
                ->editColumn('purchase_cost', fn ($row) => $this->commonUtil->num_f($row->purchase_cost, true))
                ->editColumn('accumulated_depreciation', fn ($row) => $this->commonUtil->num_f($row->accumulated_depreciation, true))
                ->addColumn('net_book_value', function ($row) {
                    return $this->commonUtil->num_f($row->purchase_cost - $row->accumulated_depreciation, true);
                })
                ->addColumn('action', function ($row) {
                    return '<a href="'.action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'show'], [$row->id]).'" class="btn btn-xs btn-info"><i class="fa fa-eye"></i> '.__('messages.view').'</a>';
                })
                ->removeColumn('id')
                ->rawColumns(['action', 'status'])
                ->make(true);
        }

        return view('fixed_assets.assets.index');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        return view('fixed_assets.assets.create')->with($this->formData($business_id));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $user_id = $request->session()->get('user.id');

            $input = $request->only(['location_id', 'fixed_asset_category_id', 'name', 'code', 'purchase_date', 'useful_life_months', 'asset_account_id', 'depreciation_account_id', 'accumulated_depreciation_account_id']);
            $input['purchase_cost'] = $this->commonUtil->num_uf($request->input('purchase_cost'));
            $input['salvage_value'] = ! empty($request->input('salvage_value')) ? $this->commonUtil->num_uf($request->input('salvage_value')) : 0;

            if (! empty($input['location_id']) && ! \App\User::can_access_this_location($input['location_id'], $business_id)) {
                throw new \InvalidArgumentException(__('lang_v1.error_location_not_permitted'));
            }
            $asset = $this->fixedAssetUtil->createAsset($input, $business_id, $user_id);

            $output = ['success' => true, 'msg' => __('fixed_asset.asset_added_success')];

            return redirect()->action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'show'], [$asset->id])->with('status', $output);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('status', ['success' => false, 'msg' => $e->getMessage()]);
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];

            return redirect()->back()->withInput()->with('status', $output);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        if (! auth()->user()->can('fixed_asset.view')) {
            abort(403, 'Unauthorized action.');
        }
        $this->authorizeAssetLocation($id);

        $business_id = request()->session()->get('user.business_id');
        $asset = FixedAsset::where('business_id', $business_id)->with(['category', 'location', 'depreciation_entries', 'disposal_account'])->findOrFail($id);

        $gl_enabled = $this->fixedAssetUtil->glEnabled($business_id);
        $disposal_accounts = $gl_enabled ? ChartOfAccount::forDropdownByCategory($business_id, 'asset') : collect();

        return view('fixed_assets.assets.show')->with(compact('asset', 'gl_enabled', 'disposal_accounts'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }
        $this->authorizeAssetLocation($id);

        $business_id = request()->session()->get('user.business_id');
        $asset = FixedAsset::where('business_id', $business_id)->findOrFail($id);

        return view('fixed_assets.assets.edit')->with(array_merge(['asset' => $asset], $this->formData($business_id)));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }
        $this->authorizeAssetLocation($id);

        try {
            $business_id = $request->session()->get('user.business_id');

            $input = $request->only(['location_id', 'fixed_asset_category_id', 'name', 'code', 'useful_life_months', 'asset_account_id', 'depreciation_account_id', 'accumulated_depreciation_account_id']);
            $input['salvage_value'] = ! empty($request->input('salvage_value')) ? $this->commonUtil->num_uf($request->input('salvage_value')) : 0;

            if (! empty($input['location_id']) && ! \App\User::can_access_this_location($input['location_id'], $business_id)) {
                throw new \InvalidArgumentException(__('lang_v1.error_location_not_permitted'));
            }
            $this->fixedAssetUtil->updateAsset($id, $input, $business_id);

            $output = ['success' => true, 'msg' => __('fixed_asset.asset_updated_success')];
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withInput()->with('status', ['success' => false, 'msg' => $e->getMessage()]);
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return redirect()->action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'show'], [$id])->with('status', $output);
    }

    /**
     * Marks the asset as disposed.
     */
    public function dispose(Request $request, $id)
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }
        $this->authorizeAssetLocation($id);

        try {
            $business_id = $request->session()->get('user.business_id');

            $this->fixedAssetUtil->disposeAsset(
                $id,
                $business_id,
                $request->input('disposed_date'),
                ! empty($request->input('disposed_amount')) ? $this->commonUtil->num_uf($request->input('disposed_amount')) : 0,
                $request->input('disposal_account_id')
            );

            $output = ['success' => true, 'msg' => __('fixed_asset.asset_disposed_success')];
        } catch (\Exception $e) {
            $output = ['success' => false, 'msg' => $this->userErrorMessage($e)];
        }

        return redirect()->action([\App\Http\Controllers\FixedAssets\FixedAssetController::class, 'show'], [$id])->with('status', $output);
    }

    protected function formData($business_id)
    {
        $categories = FixedAssetCategory::forDropdown($business_id);
        $business_locations = BusinessLocation::forDropdown($business_id);
        $accounts = ChartOfAccount::forDropdown($business_id);

        return compact('categories', 'business_locations', 'accounts');
    }

    /** A user limited to some locations reaches only the assets of those (or of none). */
    private function authorizeAssetLocation($id)
    {
        $business_id = request()->session()->get('user.business_id');
        $location_id = FixedAsset::where('business_id', $business_id)->where('id', $id)->value('location_id');
        if (! empty($location_id) && ! \App\User::can_access_this_location($location_id, $business_id)) {
            abort(403, __('lang_v1.error_location_not_permitted'));
        }
    }
}
