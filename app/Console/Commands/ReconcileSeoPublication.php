<?php

namespace App\Console\Commands;

use App\Services\ContentPublishingService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ReconcileSeoPublication extends Command
{
    protected $signature = 'seo:reconcile-publication {attempt : Publication attempt ID}
        {--external-id= : ID confirmed at the destination}
        {--published-url= : URL confirmed at the destination}
        {--confirmed-absent : The operator checked that nothing was published}';

    protected $description = 'Resolve an old unconfirmed publication after checking the destination';

    public function handle(ContentPublishingService $publisher): int
    {
        $externalId = trim((string) $this->option('external-id')) ?: null;
        $url = trim((string) $this->option('published-url')) ?: null;
        try {
            $publisher->reconcileUnconfirmed((int) $this->argument('attempt'), $externalId, $url, (bool) $this->option('confirmed-absent'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $this->info('Publication attempt reconciled.');

        return self::SUCCESS;
    }
}
