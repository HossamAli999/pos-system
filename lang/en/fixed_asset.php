<?php

return [
    // Menu / general
    'fixed_assets' => 'Fixed assets',
    'all_assets' => 'All assets',
    'categories' => 'Asset categories',

    // Categories
    'add_category' => 'Add category',
    'edit_category' => 'Edit category',
    'category_name' => 'Category name',
    'default_asset_account' => 'Default asset account',
    'default_depreciation_account' => 'Default depreciation expense account',
    'default_accumulated_depreciation_account' => 'Default accumulated depreciation account',
    'category_added_success' => 'Category added successfully.',
    'category_updated_success' => 'Category updated successfully.',
    'category_deleted_success' => 'Category deleted successfully.',
    'confirm_delete_category' => 'Are you sure you want to delete this category?',

    // Assets
    'add_asset' => 'Add fixed asset',
    'edit_asset' => 'Edit fixed asset',
    'name' => 'Name',
    'code' => 'Code',
    'category' => 'Category',
    'location' => 'Location',
    'purchase_date' => 'Purchase date',
    'purchase_cost' => 'Purchase cost',
    'salvage_value' => 'Salvage value',
    'useful_life_months' => 'Useful life (months)',
    'depreciation_method' => 'Depreciation method',
    'straight_line' => 'Straight line',
    'asset_account' => 'Asset account (overrides category default)',
    'depreciation_account' => 'Depreciation expense account (overrides category default)',
    'accumulated_depreciation_account' => 'Accumulated depreciation account (overrides category default)',
    'accumulated_depreciation' => 'Accumulated depreciation',
    'net_book_value' => 'Net book value',
    'status' => 'Status',
    'status_active' => 'Active',
    'status_disposed' => 'Disposed',
    'asset_added_success' => 'Fixed asset added successfully.',
    'asset_updated_success' => 'Fixed asset updated successfully.',
    'already_disposed' => 'This asset has already been disposed.',

    // Disposal
    'dispose_asset' => 'Dispose asset',
    'disposed_date' => 'Disposal date',
    'disposed_amount' => 'Disposal proceeds',
    'asset_disposed_success' => 'Asset marked as disposed.',

    // Depreciation
    'depreciation_history' => 'Depreciation history',
    'depreciation_date' => 'Date',
    'amount' => 'Amount',
    'depreciation_narration' => 'Monthly depreciation — :name',
    'no_depreciation_yet' => 'No depreciation posted yet.',

    // Validation
    'error_name_required' => 'Enter the asset name.',
    'error_purchase_date' => 'Enter a valid purchase date.',
    'error_purchase_cost' => 'The purchase cost must be more than zero.',
    'error_salvage_value' => 'The salvage value must be zero or more and less than the purchase cost.',
    'error_useful_life' => 'The useful life must be a whole number of months, from 1 to 1200.',
    'error_useful_life_posted' => 'The useful life can\'t be shorter than the months already depreciated.',
    'error_disposed_date' => 'The disposal date must be between the purchase date and today.',
    'error_disposed_amount' => 'The disposal proceeds can\'t be negative.',
    'error_disposal_accounts' => 'Set the asset account and the accumulated depreciation account on this asset (or its category) before disposing of it.',
    'error_disposal_account_required' => 'Choose the account the disposal proceeds were received into.',
    'disposal_account' => 'Proceeds received into',
    'disposal_entry' => 'Disposal journal entry',
    'disposal_narration' => 'Disposal of fixed asset :name',
    'disposal_gl_help' => 'A journal entry takes the asset off the books at cost, clears its accumulated depreciation and records the gain or loss.',
];
