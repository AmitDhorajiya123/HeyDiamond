<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replace the generic raw_data JSON column with one real column per CSV
     * field. The supplier file format is fixed, so typed columns are faster to
     * insert, index and query than a JSON blob for large imports.
     */
    private const HEADER_TO_COLUMN = [
        'STOCK ID' => 'stock_no',
        'STOCK NO' => 'stock_no',
        'STOCK#' => 'stock_no',
        'MFGID' => 'stock_no',
        'LAB' => 'lab',
        'STATUS' => 'status_value',
        'CITY' => 'city',
        'COUNTRY' => 'country',
        'REPORT#' => 'report_no',
        'REPORT NO' => 'report_no',
        'REPORTNO' => 'report_no',
        'SHAPE' => 'shape',
        'CARAT' => 'carat',
        'CTS' => 'carat',
        'WEIGHT' => 'carat',
        'COLOR' => 'color',
        'FANCY COLOR' => 'fancy_color',
        'FANCYCOLOR' => 'fancy_color',
        'FANCY COLOR INTENSITY' => 'fancy_color_intensity',
        'FANCYCOLORINTENSITY' => 'fancy_color_intensity',
        'CLARITY' => 'clarity',
        'PR/CT' => 'price_per_ct',
        'PRICE/CT' => 'price_per_ct',
        'AMOUNT' => 'amount',
        'TOTAL PRICE' => 'amount',
        'TOTALPRICE' => 'amount',
        'CUT' => 'cut',
        'POLISH' => 'polish',
        'SYMMETRY' => 'symmetry',
        'FLUORESCENCE' => 'fluorescence',
        'FLUORESCENCE INTENSITY' => 'fluorescence',
        'MEASUREMENT' => 'measurement',
        'MEASUREMENTS' => 'measurement',
        'RATIO' => 'ratio',
        'DEPTH%' => 'depth',
        'DEPTH' => 'depth',
        'TABLE%' => 'table_percentage',
        'TABLE' => 'table_percentage',
        'LASER SCRIBE' => 'laser_scribe',
        'LASERSCRIBE' => 'laser_scribe',
        'GROWTH TYPE' => 'growth_type',
        'GROWTHTYPE' => 'growth_type',
        'IMAGE LINK' => 'image_link',
        'IMAGELINK' => 'image_link',
        'VIDEO LINK' => 'video_link',
        'VIDEOLINK' => 'video_link',
        'CERTIFICATE LINK' => 'certificate_link',
        'CERTIFICATELINK' => 'certificate_link',
        'REPORT LINK' => 'certificate_link',
        'REPORTLINK' => 'certificate_link',
        'MEMBER COMMENTS' => 'member_comments',
        'MEMBERCOMMENTS' => 'member_comments',
    ];

    private const SHORT_COLUMNS = [
        'stock_no', 'lab', 'status_value', 'city', 'country', 'report_no',
        'shape', 'carat', 'color', 'fancy_color', 'fancy_color_intensity',
        'clarity', 'price_per_ct', 'amount', 'cut', 'polish', 'symmetry',
        'fluorescence', 'measurement', 'ratio', 'depth', 'table_percentage',
        'laser_scribe', 'growth_type',
    ];

    private const LINK_COLUMNS = ['image_link', 'video_link', 'certificate_link'];

    public function up(): void
    {
        if (!Schema::hasTable('import_items')) {
            return;
        }

        Schema::table('import_items', function (Blueprint $table) {
            foreach (self::SHORT_COLUMNS as $column) {
                $table->string($column, 191)->nullable()->after('row_number');
            }

            foreach (self::LINK_COLUMNS as $column) {
                $table->string($column, 500)->nullable()->after('row_number');
            }

            $table->text('member_comments')->nullable()->after('row_number');
            $table->index('stock_no', 'import_items_stock_no_index');
        });

        // Preserve any rows staged by the previous JSON-based version.
        if (Schema::hasColumn('import_items', 'raw_data')) {
            DB::table('import_items')
                ->whereNotNull('raw_data')
                ->chunkById(200, function ($items) {
                    foreach ($items as $item) {
                        $raw = json_decode($item->raw_data, true);

                        if (!is_array($raw)) {
                            continue;
                        }

                        $values = [];

                        foreach ($raw as $header => $value) {
                            $normalised = preg_replace('/\s+/', ' ', strtoupper(trim((string) $header)));
                            $column = self::HEADER_TO_COLUMN[$normalised] ?? null;

                            if ($column && is_scalar($value)) {
                                $values[$column] = (string) $value;
                            }
                        }

                        if ($values) {
                            DB::table('import_items')->where('id', $item->id)->update($values);
                        }
                    }
                });

            Schema::table('import_items', function (Blueprint $table) {
                $table->dropColumn('raw_data');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('import_items')) {
            return;
        }

        Schema::table('import_items', function (Blueprint $table) {
            $table->json('raw_data')->nullable()->after('row_number');
        });

        Schema::table('import_items', function (Blueprint $table) {
            $table->dropIndex('import_items_stock_no_index');

            foreach (array_merge(self::SHORT_COLUMNS, self::LINK_COLUMNS, ['member_comments']) as $column) {
                $table->dropColumn($column);
            }
        });
    }
};
