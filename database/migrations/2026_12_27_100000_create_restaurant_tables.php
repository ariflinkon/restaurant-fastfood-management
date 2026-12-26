<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * All money is in paisa. `rev` is the number of the change of the restaurant in which a row was last written: a device asks for everything after
 * the number it has (App\Services\Feed). `uuid` is made on the device, so a row that is sent twice is still one row.
 */
return new class extends Migration
{
    private const MADE = ['platform_settings', 'shops', 'branches', 'members', 'devices', 'logins', 'ops', 'conflicts', 'counters', 'parties', 'goods', 'stocks', 'lots', 'moves', 'orders', 'order_items', 'shifts', 'bills', 'entries', 'records', 'files', 'messages', 'audits'];

    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $t): void {
            $t->string('name', 60)->primary();
            $t->longText('value');
            $t->timestamps();
        });
        Schema::create('shops', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->unsignedBigInteger('hub_user_id')->nullable()->unique();
            $t->string('slug', 60)->unique();
            $t->string('name', 120);
            $t->string('phone', 20)->nullable();
            $t->string('address', 300)->nullable();
            $t->string('logo', 100)->nullable();
            $t->string('tv_token', 40)->unique();                       // the screen with the tokens, for a television
            $t->json('settings');
            $t->json('access')->nullable();
            $t->timestamp('access_checked_at')->nullable();
            $t->timestamp('active_at')->nullable();
            $t->string('suspended_reason', 300)->nullable();
            $t->timestamp('delete_requested_at')->nullable();
            $t->timestamp('backup_at')->nullable();
            $t->unsignedBigInteger('rev')->default(0);
            $t->timestamps();
        });
        $own = function (Blueprint $t, bool $synced = true): void {
            $t->id();
            $t->foreignId('shop_id')->constrained()->cascadeOnDelete();
            if ($synced) {
                $t->uuid('uuid');
                $t->unsignedBigInteger('rev')->default(0);
                $t->unique(['shop_id', 'uuid']);
                $t->index(['shop_id', 'rev']);
            }
        };
        Schema::create('branches', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->string('name', 80);
            $t->string('address', 300)->nullable();
            $t->string('phone', 20)->nullable();
            $t->boolean('is_kitchen')->default(false);                  // a central kitchen that cooks for the others
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('members', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('hub_user_id')->nullable()->unique();
            $t->string('name', 80);
            $t->string('phone', 20)->nullable();
            $t->string('role', 12);
            $t->json('rights')->nullable();                             // what the owner allowed beyond the role, and the highest discount
            $t->json('pay')->nullable();                                // {type, amount, food, commission}
            $t->json('prefs')->nullable();                              // letters, size and language, the same on every device
            $t->string('pin')->nullable();
            $t->unsignedInteger('pin_misses')->default(0);
            $t->timestamp('pin_locked_until')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('devices', function (Blueprint $t) use ($own): void {
            $own($t, false);
            $t->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('prefix', 4);                                    // stands before the number of every bill and token this device writes
            $t->string('token', 64)->nullable()->unique();
            $t->string('join_code', 64)->nullable()->unique();
            $t->timestamp('join_until')->nullable();
            $t->timestamp('seen_at')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            $t->unique(['shop_id', 'prefix']);
        });
        Schema::create('logins', function (Blueprint $t) use ($own): void {
            $own($t, false);
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->nullable()->constrained()->cascadeOnDelete();
            $t->boolean('by_pin')->default(false);
            $t->string('token', 64)->unique();
            $t->string('agent', 190)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('seen_at')->nullable();
            $t->timestamps();
        });
        Schema::create('ops', function (Blueprint $t) use ($own): void {
            $own($t, false);
            $t->uuid('uuid');
            $t->string('type', 40);
            $t->json('result')->nullable();
            $t->foreignId('member_id')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->unique(['shop_id', 'uuid']);
        });
        Schema::create('conflicts', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable();
            $t->string('type', 40);
            $t->longText('data');
            $t->string('reason', 40);
            $t->string('bn', 500);
            $t->string('en', 500);
            $t->string('state', 10)->default('open');
            $t->timestamp('at')->nullable();
            $t->timestamps();
        });
        Schema::create('counters', function (Blueprint $t) use ($own): void {
            $own($t, false);
            $t->string('name', 60);
            $t->unsignedBigInteger('value')->default(0);
            $t->unique(['shop_id', 'name']);
        });
        Schema::create('parties', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->string('kind', 12);                                     // customer, office, supplier, platform, staff
            $t->string('name', 120);
            $t->string('phone', 20)->nullable();
            $t->string('address', 300)->nullable();
            $t->date('birthday')->nullable();
            $t->bigInteger('due')->default(0);                          // what they owe us; the sum of their lines in the book
            $t->integer('points')->default(0);
            $t->unsignedInteger('visits')->default(0);
            $t->bigInteger('spent')->default(0);
            $t->timestamp('last_at')->nullable();
            $t->json('data')->nullable();                               // contract of a platform, stamps and favourites of a customer
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['shop_id', 'phone']);
        });
        Schema::create('goods', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->string('name', 120);
            $t->string('kind', 10)->default('raw');                     // raw, semi (made here), pack (packets, gas, ice, tissue)
            $t->string('category', 60)->nullable();
            $t->string('base', 4);                                      // g, ml or pcs
            $t->json('units')->nullable();                              // [{name, factor}] such as বস্তা = 50000 g
            $t->double('low')->default(0);
            $t->double('trim')->default(0);                             // percent that is lost when it is cut and cleaned
            $t->double('avg_cost')->default(0);                         // paisa for one g, ml or piece
            $t->double('last_cost')->default(0);
            $t->unsignedInteger('shelf_days')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('stocks', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('good_id')->constrained()->cascadeOnDelete();
            $t->double('qty')->default(0);
            $t->timestamps();
            $t->unique(['branch_id', 'good_id']);
        });
        Schema::create('lots', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('good_id')->constrained()->cascadeOnDelete();
            $t->date('got_on');
            $t->date('expires_on')->nullable();
            $t->double('qty');
            $t->double('left');
            $t->timestamps();
            $t->index(['branch_id', 'good_id', 'left']);
        });
        Schema::create('moves', function (Blueprint $t) use ($own): void {   // the book of the store room, append-only
            $own($t);
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('good_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable();
            $t->foreignId('party_id')->nullable();
            $t->string('reason', 12);                                   // buy, use, back, waste, count, staff, owner, send, receive, make, event
            $t->double('qty');
            $t->bigInteger('cost');
            $t->string('ref', 60)->nullable();
            $t->string('text', 200)->nullable();
            $t->date('day');
            $t->timestamps();
            $t->index(['shop_id', 'good_id', 'reason', 'day']);
            $t->index(['shop_id', 'day', 'reason']);
        });
        Schema::create('orders', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->string('no', 12);                                       // the token: letters of the device and a number that starts anew every day
            $t->date('day');
            $t->string('type', 10);                                     // dine, parcel, delivery, platform, pre
            $t->string('source', 8)->default('staff');                  // staff, qr, web
            $t->string('state', 10);                                    // asked, open, closed, cancelled, refused, merged
            $t->foreignId('party_id')->nullable();
            $t->foreignId('platform_id')->nullable();
            $t->foreignId('member_id')->nullable();
            $t->foreignId('rider_id')->nullable();
            $t->json('tables')->nullable();                             // uuids of the tables
            $t->unsignedInteger('guests')->nullable();
            $t->string('name', 120)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('note', 300)->nullable();
            $t->json('data')->nullable();                               // address, area, fee, number at the platform, times of the delivery
            $t->string('token', 40)->unique();
            $t->timestamp('due_at')->nullable();
            $t->timestamp('billed_at')->nullable();                     // when the bill was asked for
            $t->timestamp('at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index(['shop_id', 'state']);
            $t->index(['shop_id', 'day']);
        });
        Schema::create('order_items', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable();
            $t->uuid('item');
            $t->string('variant', 40)->nullable();
            $t->string('name', 160);
            $t->json('addons')->nullable();                             // [{id, name, price}]
            $t->uuid('parent')->nullable();                             // the combo a dish belongs to
            $t->boolean('is_combo')->default(false);
            $t->double('qty');
            $t->double('billed')->default(0);
            $t->bigInteger('price')->default(0);                        // for one, with what was added
            $t->string('note', 200)->nullable();
            $t->string('station', 40)->nullable();
            $t->string('state', 10);                                    // asked, held, new, cooking, ready, served, cancelled
            $t->unsignedInteger('minutes')->default(0);
            $t->unsignedInteger('kot')->default(0);                     // which ticket of the order
            $t->bigInteger('cost')->default(0);
            $t->longText('uses')->nullable();                           // what left the store room for it
            $t->uuid('pot')->nullable();
            $t->string('reason', 200)->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('cooking_at')->nullable();
            $t->timestamp('ready_at')->nullable();
            $t->timestamp('served_at')->nullable();
            $t->timestamps();
            $t->index(['shop_id', 'item', 'sent_at']);
        });
        Schema::create('shifts', function (Blueprint $t) use ($own): void {
            $own($t);
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('opened_by')->nullable();
            $t->foreignId('closed_by')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->bigInteger('opening')->default(0);
            $t->bigInteger('counted')->nullable();
            $t->bigInteger('expected')->nullable();
            $t->bigInteger('diff')->nullable();
            $t->json('notes')->nullable();
            $t->string('text', 300)->nullable();
            $t->timestamps();
        });
        Schema::create('bills', function (Blueprint $t) use ($own): void {   // append-only; a refund is a bill of its own
            $own($t);
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_id')->nullable();
            $t->foreignId('party_id')->nullable();
            $t->foreignId('platform_id')->nullable();
            $t->foreignId('member_id')->nullable();
            $t->foreignId('waiter_id')->nullable();
            $t->foreignId('shift_id')->nullable();
            $t->foreignId('refund_of_id')->nullable();
            $t->string('no', 20);
            $t->string('token', 40)->unique();
            $t->string('type', 10);
            $t->string('source', 8)->default('staff');
            $t->json('tables')->nullable();
            $t->json('lines');                                          // [{line, item, variant, name, addons, qty, price, cost, category}]
            $t->bigInteger('sub');
            $t->bigInteger('discount')->default(0);
            $t->json('why')->nullable();                                // offer, coupon, points and who allowed the discount
            $t->bigInteger('service')->default(0);
            $t->bigInteger('packing')->default(0);
            $t->bigInteger('fee')->default(0);
            $t->bigInteger('tips')->default(0);
            $t->double('vat_rate')->default(0);
            $t->boolean('vat_in')->default(true);
            $t->bigInteger('vat')->default(0);
            $t->bigInteger('rounding')->default(0);
            $t->bigInteger('total');
            $t->bigInteger('paid')->default(0);
            $t->bigInteger('due')->default(0);
            $t->bigInteger('cost')->default(0);
            $t->bigInteger('cut')->default(0);                          // what the platform keeps, by the contract of that day
            $t->json('payments')->nullable();
            $t->json('split')->nullable();                              // how the bill was shared at the table
            $t->json('buyer')->nullable();                              // name, address and BIN for the VAT invoice
            $t->string('efd', 60)->nullable();
            $t->string('reason', 200)->nullable();
            $t->unsignedInteger('minutes')->default(0);
            $t->timestamp('at')->nullable();
            $t->date('day');
            $t->timestamps();
            $t->unique(['shop_id', 'no']);
            $t->index(['shop_id', 'day']);
        });
        Schema::create('entries', function (Blueprint $t) use ($own): void {   // the book of money, append-only
            $own($t);
            $t->uuid('batch');
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable();
            $t->foreignId('party_id')->nullable();
            $t->foreignId('shift_id')->nullable();
            $t->string('kind', 16);
            $t->string('account', 10)->nullable();
            $t->bigInteger('money')->default(0);
            $t->bigInteger('owed')->default(0);
            $t->string('category', 40)->nullable();
            $t->string('ref', 60)->nullable();
            $t->string('text', 300)->nullable();
            $t->date('day');
            $t->foreignId('undoes_id')->nullable();
            $t->timestamps();
            $t->index(['shop_id', 'account']);
            $t->index(['party_id']);
            $t->index(['shop_id', 'day', 'kind']);
            $t->index(['shop_id', 'ref']);
        });
        Schema::create('records', function (Blueprint $t) use ($own): void {   // everything that is only written down: App\Support\Kinds
            $own($t);
            $t->string('kind', 12);
            $t->foreignId('branch_id')->nullable();
            $t->foreignId('member_id')->nullable();
            $t->string('ref', 60)->nullable();
            $t->date('day')->nullable();
            $t->longText('data');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['shop_id', 'kind', 'day']);
            $t->index(['kind', 'ref']);
        });
        Schema::create('files', function (Blueprint $t) use ($own): void {
            $own($t, false);
            $t->uuid('uuid')->unique();
            $t->foreignId('member_id')->nullable();
            $t->string('subject', 12);
            $t->uuid('subject_uuid');
            $t->unsignedBigInteger('bytes')->default(0);
            $t->timestamps();
            $t->index(['shop_id', 'subject', 'subject_uuid']);
        });
        Schema::create('messages', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $t->string('channel', 10);
            $t->string('event', 30);
            $t->string('address', 190);
            $t->text('body');
            $t->unsignedInteger('parts')->default(1);
            $t->unsignedInteger('cost')->default(0);
            $t->string('state', 10);
            $t->string('month', 7);
            $t->string('ref', 80)->nullable();
            $t->string('reason', 200)->nullable();
            $t->timestamps();
            $t->index(['state', 'created_at']);
            $t->index(['shop_id', 'month', 'channel']);
        });
        Schema::create('audits', function (Blueprint $t) use ($own): void {
            $own($t, false);
            $t->foreignId('member_id')->nullable();
            $t->string('action', 40);
            $t->string('subject', 200)->nullable();
            $t->json('details')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['shop_id', 'action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::withoutForeignKeyConstraints(fn () => array_map(Schema::dropIfExists(...), array_reverse(self::MADE)));
    }
};
