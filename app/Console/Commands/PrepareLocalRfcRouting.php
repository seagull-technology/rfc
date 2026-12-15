<?php

namespace App\Console\Commands;

use App\Services\RfcRoutingInstaller;
use App\Support\RfcRouting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PrepareLocalRfcRouting extends Command
{
    protected $signature = 'rfc:prepare-local-routing {--apply : Write the reviewed local rules}';

    protected $description = 'Prepare the December RFC routing comparison in a local database only';

    // Superseded local defaults. Never clear rules or overwrite manual changes on a subsequent run.
    private const LEGACY = [
        'Application Public Security -> Public Security Directorate',
        'Application Digital Economy -> Telecommunications Regulatory Commission',
        'Application Environment -> Royal Society for the Conservation of Nature',
        'Application Municipalities -> Greater Amman Municipality',
        'Application Heritage -> Department of Antiquities',
        'Application Heritage -> Jordanian Company for Heritage Revival',
        'Application Customs Imported Equipment -> Jordan Customs',
        'Application Military Border Equipment -> Military Media Directorate',
        'Application Military Support -> Military Media Directorate',
    ];

    public function handle(): int
    {
        $connection = DB::connection();
        $local = app()->environment('local') && $connection->getDriverName() === 'mysql'
            && $connection->getConfig('host') === '127.0.0.1' && $connection->getDatabaseName() === 'film_house';
        $test = app()->environment('testing') && $connection->getDriverName() === 'sqlite'
            && $connection->getDatabaseName() === ':memory:';
        if (! $local && ! $test) {
            $this->error('Refusing to change routing outside the local RFC database.');

            return self::FAILURE;
        }

        $definitions = ['application' => RfcRouting::productionRules(), 'scouting' => RfcRouting::scoutingRules()];
        $this->info('Local only. '.count($definitions['application']).' production rules and '.count($definitions['scouting']).' scouting rules.');
        if (! $this->option('apply')) {
            $this->line('Preview only. Use --apply to install missing rules.');

            return self::SUCCESS;
        }

        $result = app(RfcRoutingInstaller::class)->installDefaults(self::LEGACY);
        $this->info("Created {$result['created']} rules. Retired {$result['retired']} old defaults.");

        return self::SUCCESS;
    }
}
