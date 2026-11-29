<?php

namespace App\Console\Commands;

use App\Business;
use App\Utils\FixedAssetUtil;
use Illuminate\Console\Command;

class RunFixedAssetDepreciation extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'pos:runFixedAssetDepreciation';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Posts straight-line depreciation for every active fixed asset, for every business';

    protected $fixedAssetUtil;

    public function __construct(FixedAssetUtil $fixedAssetUtil)
    {
        parent::__construct();

        $this->fixedAssetUtil = $fixedAssetUtil;
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $businesses = Business::pluck('id');

        foreach ($businesses as $business_id) {
            $result = $this->fixedAssetUtil->runMonthlyDepreciation($business_id);
            $this->info("Business {$business_id}: posted {$result['posted']}, skipped {$result['skipped']}.");
        }
    }
}
