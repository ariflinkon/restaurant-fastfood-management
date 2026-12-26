<?php

namespace App\Console\Commands;

use App\Models\Shop;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Removes one restaurant with everything it ever wrote. The ledgers are locked against every other delete. */
class Forget extends Command
{
    protected $signature = 'resto:forget {id : the number of the restaurant} {--yes : do not ask}';

    protected $description = 'Deletes one restaurant and all of its data for good';

    public function handle(): int
    {
        $shop = Shop::findOrFail($this->argument('id'));
        if (! $this->option('yes') && ! $this->confirm("Delete \"$shop->name\" and everything in it?")) {
            return self::FAILURE;
        }
        self::shop($shop);
        $this->info("\"$shop->name\" is gone.");

        return self::SUCCESS;
    }

    public static function shop(Shop $shop): void
    {
        // The books go with their shop: a cascade of MySQL does not wake the locks of single rows. SQLite does, so there they are lifted for a moment.
        DB::transaction(function () use ($shop): void {
            $locks = DB::getDriverName() === 'sqlite' ? DB::table('sqlite_master')->where('type', 'trigger')->where('name', 'like', '%_no_delete')->pluck('sql', 'name') : collect();
            $locks->each(fn (string $sql, string $name) => DB::unprepared("drop trigger $name"));
            DB::table('shops')->where('id', $shop->id)->delete();
            $locks->each(fn (string $sql) => DB::unprepared($sql));
        });
        Storage::disk('local')->deleteDirectory("files/$shop->id");
        Storage::disk('local')->deleteDirectory("shops/$shop->uuid");
    }
}
