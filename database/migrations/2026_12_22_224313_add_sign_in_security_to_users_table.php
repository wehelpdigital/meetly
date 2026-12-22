<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign in with Google and two-step sign-in (2026-12-22).
 *
 *   users.google_id                  the Google account (its "sub") that may sign in to this account
 *   users.password_unset             made with Google: the person has never chosen a password
 *   users.two_factor_secret          the authenticator app's key (encrypted)
 *   users.two_factor_confirmed_at    the authenticator app is on
 *   users.two_factor_email_at        codes by e-mail are on
 *   users.two_factor_recovery_codes  hashes of the unused recovery codes (encrypted)
 *   users.two_factor_last_step       the last authenticator code used (30-second step), so one code works once
 *   cloud_apps.sign_in               Meetly's Google project also signs people in (Admin › Cloud saving)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_id', 64)->nullable()->unique();
            $table->boolean('password_unset')->default(false);
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('two_factor_email_at')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->unsignedBigInteger('two_factor_last_step')->nullable();
        });

        Schema::table('cloud_apps', function (Blueprint $table) {
            $table->boolean('sign_in')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('cloud_apps', function (Blueprint $table) {
            $table->dropColumn('sign_in');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['google_id']);
            $table->dropColumn(['google_id', 'password_unset', 'two_factor_secret', 'two_factor_confirmed_at', 'two_factor_email_at', 'two_factor_recovery_codes', 'two_factor_last_step']);
        });
    }
};
