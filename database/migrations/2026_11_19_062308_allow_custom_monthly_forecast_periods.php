<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $valid = $this->validPeriod('forecast_quarter', false, true);
            // Leave room for a trailing character so MySQL validates it before it can be truncated.
            DB::statement(<<<SQL
                ALTER TABLE forecasts
                    ADD COLUMN training_end_exclusive DATE NULL,
                    MODIFY COLUMN forecast_quarter VARCHAR(16) NOT NULL,
                    DROP CHECK forecasts_quarter_format,
                    ADD CONSTRAINT forecasts_period_format CHECK ({$valid})
                SQL);

            return;
        }

        Schema::table('forecasts', function (Blueprint $table): void {
            $table->date('training_end_exclusive')->nullable();
        });
        $this->replaceSqliteTriggers(true);
    }

    public function down(): void
    {
        $difference = $this->monthDifference('forecast_quarter');
        if (DB::table('forecasts')->whereNotNull('training_end_exclusive')->exists()
            || DB::table('forecasts')->where('forecast_quarter', 'like', '%/%')->whereRaw("({$difference}) <> 2")->exists()) {
            throw new RuntimeException('Cannot narrow forecast periods or discard recorded training dates. Preserve these rows and use a forward migration.');
        }

        if (DB::getDriverName() !== 'sqlite') {
            $valid = $this->validPeriod('forecast_quarter', false, false);
            DB::statement(<<<SQL
                ALTER TABLE forecasts
                    DROP COLUMN training_end_exclusive,
                    MODIFY COLUMN forecast_quarter VARCHAR(15) NOT NULL,
                    DROP CHECK forecasts_period_format,
                    ADD CONSTRAINT forecasts_quarter_format CHECK ({$valid})
                SQL);

            return;
        }

        Schema::table('forecasts', function (Blueprint $table): void {
            $table->dropColumn('training_end_exclusive');
        });
        $this->replaceSqliteTriggers(false);
    }

    private function replaceSqliteTriggers(bool $custom): void
    {
        $valid = $this->validPeriod('NEW.forecast_quarter', true, $custom);
        foreach (['insert', 'update'] as $event) {
            DB::statement("DROP TRIGGER IF EXISTS forecasts_valid_{$event}_check");
            $operation = $event === 'insert' ? 'INSERT' : 'UPDATE OF method, predicted_demand, forecast_quarter';
            DB::statement(<<<SQL
                CREATE TRIGGER forecasts_valid_{$event}_check
                BEFORE {$operation} ON forecasts
                WHEN NEW.method NOT IN ('moving_average', 'linear_trend', 'additive_holt_winters')
                    OR NEW.predicted_demand < 0 OR NOT ({$valid})
                BEGIN
                    SELECT RAISE(ABORT, 'Invalid forecast.');
                END
                SQL);
        }
    }

    /** @param literal-string $field */
    private function validPeriod(string $field, bool $sqlite, bool $custom): string
    {
        $legacy = $sqlite
            ? "{$field} GLOB '[0-9][0-9][0-9][0-9]-Q[1-4]' AND length({$field}) = 7"
            : "REGEXP_LIKE({$field}, '^[0-9]{4}-Q[1-4]$', 'c') AND CHAR_LENGTH({$field}) = 7";
        $monthly = $sqlite
            ? "{$field} GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]/[0-9][0-9][0-9][0-9]-[0-9][0-9]' AND length({$field}) = 15"
            : "REGEXP_LIKE({$field}, '^[0-9]{4}-[0-9]{2}/[0-9]{4}-[0-9]{2}$', 'c') AND CHAR_LENGTH({$field}) = 15";
        $difference = $this->monthDifference($field);
        $span = $custom ? 'BETWEEN 0 AND 11' : '= 2';

        return "(({$legacy}) AND substr({$field}, 1, 4) <> '0000')
            OR (({$monthly}) AND substr({$field}, 1, 4) <> '0000' AND substr({$field}, 9, 4) <> '0000'
                AND substr({$field}, 6, 2) BETWEEN '01' AND '12' AND substr({$field}, 14, 2) BETWEEN '01' AND '12'
                AND ({$difference}) {$span})";
    }

    /**
     * @param  literal-string  $field
     * @return literal-string
     */
    private function monthDifference(string $field): string
    {
        return "(substr({$field}, 9, 4) * 12 + substr({$field}, 14, 2)) - (substr({$field}, 1, 4) * 12 + substr({$field}, 6, 2))";
    }
};
