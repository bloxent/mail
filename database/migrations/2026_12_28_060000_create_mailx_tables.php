<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // All times are seconds since 1970. No foreign keys: the listeners of the provider clear up, and a letter never fails because of a row.
    public function up(): void
    {
        // Which letters of the panel go out in own words. Without a row: the panel's own text.
        Schema::create('mailx_kinds', function (Blueprint $table): void {
            $table->string('kind', 40)->primary();
            $table->boolean('on')->default(false);
            // The last time the own text could not be used and the panel's went out instead.
            $table->string('fault', 300)->nullable();
            $table->unsignedBigInteger('fault_at')->nullable();
        });
        Schema::create('mailx_letters', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('kind', 40);
            $table->string('lang', 8);
            $table->mediumText('doc');
            $table->unsignedInteger('version')->default(1);
            $table->string('by_name', 191)->nullable();
            $table->unsignedBigInteger('at');
            $table->unique(['kind', 'lang']);
        });
        // The look and who may write.
        Schema::create('mailx_kept', function (Blueprint $table): void {
            $table->string('name', 40)->primary();
            $table->mediumText('value');
            $table->unsignedInteger('version')->default(1);
        });
        Schema::create('mailx_pictures', function (Blueprint $table): void {
            $table->increments('id');
            $table->char('hash', 64)->unique();
            $table->string('mime', 20);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->unsignedInteger('size');
            $table->longText('data');
            $table->unsignedBigInteger('at');
        });
        // Letters to many. draft, planned, going, paused, stopped, done
        Schema::create('mailx_sendings', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('state', 10)->index();
            $table->string('subject', 300)->default('');
            $table->mediumText('letters');
            $table->text('who');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('user_id');
            $table->string('by_name', 191);
            $table->unsignedBigInteger('plan_at')->nullable();
            $table->unsignedBigInteger('began_at')->nullable();
            $table->unsignedBigInteger('ended_at')->nullable();
            // Something is wrong for everybody, the mail server away for one: nothing goes before this time.
            $table->unsignedBigInteger('hold_until')->default(0);
            $table->unsignedSmallInteger('holds')->default(0);
            $table->string('trouble', 40)->nullable();
            // The numbers of people, kept when the list of names is cleared.
            $table->text('counts')->nullable();
            $table->unsignedBigInteger('at');
        });
        // One row for each person of a sending: that is why nobody gets one twice. waiting, going, sent, failed, unsure, left
        Schema::create('mailx_to', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('sending_id');
            $table->unsignedInteger('user_id')->index();
            $table->string('state', 10)->default('waiting');
            $table->string('reason', 40)->nullable();
            $table->string('detail', 300)->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->unsignedBigInteger('again_at')->default(0);
            $table->unsignedBigInteger('at')->nullable()->index();
            $table->unique(['sending_id', 'user_id']);
            $table->index(['sending_id', 'state', 'again_at']);
        });
        // Every letter of the panel: to whom, which, and whether the mail server took it. Never what it said.
        Schema::create('mailx_sent', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->char('nid', 36)->nullable()->index();
            $table->string('kind', 40);
            $table->string('source', 100)->nullable();
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->string('address', 191);
            $table->string('server', 36)->nullable();
            $table->string('about', 191)->nullable();
            $table->unsignedInteger('sending_id')->nullable();
            // begun, sent, failed
            $table->string('state', 10);
            $table->string('reason', 40)->nullable();
            $table->string('detail', 300)->nullable();
            $table->unsignedTinyInteger('tries')->default(1);
            $table->boolean('own')->default(false);
            $table->unsignedBigInteger('at')->index();
            $table->index(['state', 'at']);
        });
        // People who switched off letters to many.
        Schema::create('mailx_off', function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->primary();
            $table->unsignedBigInteger('at');
        });
    }

    public function down(): void
    {
        foreach (['off', 'sent', 'to', 'sendings', 'pictures', 'kept', 'letters', 'kinds'] as $table) {
            Schema::dropIfExists("mailx_$table");
        }
    }
};
