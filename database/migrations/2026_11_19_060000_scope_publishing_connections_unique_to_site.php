<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A publishing connection is unique per (account, site, provider): a single
     * account may connect several managed sites to the same provider (for
     * example several Mono Blog or Mono Quick Creator sites), while Wix keeps a
     * single form option.
     */
    public function up(): void
    {
        Schema::table('site_publishing_connections', function (Blueprint $table): void {
            // Recreate the wider uniqueness guard before dropping the narrower
            // one so there is never a window without a uniqueness guarantee.
            $table->unique(
                ['user_id', 'site_id', 'provider'],
                'site_publishing_connections_user_site_provider_unique',
            );

            $table->dropUnique('uniq_user_publishing_provider');
        });
    }

    /**
     * Recreate the original per-account index. It is added before the per-site
     * guard is dropped so that, when it fails naturally (multiple rows already
     * share an account and provider), the current uniqueness guard remains in
     * place instead of leaving the table unguarded.
     */
    public function down(): void
    {
        Schema::table('site_publishing_connections', function (Blueprint $table): void {
            $table->unique(
                ['user_id', 'provider'],
                'uniq_user_publishing_provider',
            );

            $table->dropUnique('site_publishing_connections_user_site_provider_unique');
        });
    }
};
