<?php

namespace App\Http\Controllers\FixedAssets;

use App\ChartOfAccount;
use App\FixedAssetCategory;
use App\Http\Controllers\Controller;
use App\Utils\FixedAssetUtil;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class FixedAssetCategoryController extends Controller
{
    protected $fixedAssetUtil;

    public function __construct(FixedAssetUtil $fixedAssetUtil)
    {
        $this->fixedAssetUtil = $fixedAssetUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        if (request()->ajax()) {
            $categories = FixedAssetCategory::where('business_id', $business_id)->select(['id', 'name']);

            return DataTables::of($categories)
                ->addColumn('action', function ($row) {
                    return '<button data-href="'.action([\App\Http\Controllers\FixedAssets\FixedAssetCategoryController::class, 'edit'], [$row->id]).'" class="btn btn-xs btn-primary btn-modal" data-container=".fixed_asset_category_modal"><i class="glyphicon glyphicon-edit"></i> '.__('messages.edit').'</button>
                        &nbsp;
                        <button data-href="'.action([\App\Http\Controllers\FixedAssets\FixedAssetCategoryController::class, 'destroy'], [$row->id]).'" class="btn btn-xs btn-danger delete_fixed_asset_category_button"><i class="glyphicon glyphicon-trash"></i> '.__('messages.delete').'</button>';
                })
                ->removeColumn('id')
                ->rawColumns(['action'])
                ->make(true);
        }

        return view('fixed_assets.categories.index');
    }

    public function create()
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $accounts = ChartOfAccount::forDropdown($business_id);

        return view('fixed_assets.categories.create')->with(compact('accounts'));
    }

    public function store(Request $request)
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');

            $this->fixedAssetUtil->createCategory($request->only([
                'name', 'default_asset_account_id', 'default_depreciation_account_id', 'default_accumulated_depreciation_account_id',
            ]), $business_id);

            $output = ['success' => true, 'msg' => __('fixed_asset.category_added_success')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }

    public function edit($id)
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $category = FixedAssetCategory::where('business_id', $business_id)->findOrFail($id);
            $accounts = ChartOfAccount::forDropdown($business_id);

            return view('fixed_assets.categories.edit')->with(compact('category', 'accounts'));
        }
    }

    public function update(Request $request, $id)
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $category = FixedAssetCategory::where('business_id', $business_id)->findOrFail($id);
            $this->fixedAssetUtil->assertBelongsToBusiness($business_id, ['chart_of_accounts' => [
                $request->input('default_asset_account_id'),
                $request->input('default_depreciation_account_id'),
                $request->input('default_accumulated_depreciation_account_id'),
            ]]);
            $category->fill($request->only([
                'name', 'default_asset_account_id', 'default_depreciation_account_id', 'default_accumulated_depreciation_account_id',
            ]));
            $category->save();

            $output = ['success' => true, 'msg' => __('fixed_asset.category_updated_success')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }

    public function destroy($id)
    {
        if (! auth()->user()->can('fixed_asset.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            FixedAssetCategory::where('business_id', $business_id)->findOrFail($id)->delete();

            $output = ['success' => true, 'msg' => __('fixed_asset.category_deleted_success')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }
}
