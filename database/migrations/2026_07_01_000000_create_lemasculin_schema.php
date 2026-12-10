<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable()->unique();
            $t->string('phone', 30)->nullable()->unique();
            $t->string('password');
            $t->string('role', 20)->default('client'); // admin | employee | client
            $t->boolean('active')->default(true);
            $t->string('job_title')->nullable();
            $t->unsignedBigInteger('client_id')->nullable()->index(); // fiche client reliée (comptes en ligne)
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('cache', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration');
        });

        Schema::create('services', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->text('description')->nullable();
            $t->unsignedBigInteger('price')->nullable(); // null = tarif sur demande
            $t->unsignedInteger('duration_minutes')->default(30);
            $t->string('category', 20)->default('coiffure');
            $t->boolean('featured')->default(false);
            $t->boolean('is_active')->default(true);
            $t->string('image')->nullable();
            $t->string('image_alt')->nullable();
            $t->string('image_position')->nullable();
            $t->unsignedInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('service_user', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->primary(['user_id', 'service_id']);
        });

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('category')->nullable();
            $t->string('brand')->nullable();
            $t->text('description')->nullable();
            $t->string('sku')->unique();
            $t->integer('current_stock')->default(0);
            $t->unsignedBigInteger('unit_price')->default(0);
            $t->boolean('is_active')->default(true);
            $t->string('image')->nullable();
            $t->timestamps();
        });

        Schema::create('opening_hours', function (Blueprint $t) {
            $t->unsignedTinyInteger('day_of_week')->primary(); // 1 = lundi … 7 = dimanche
            $t->boolean('is_open')->default(false);
            $t->json('ranges')->nullable();
        });

        Schema::create('closed_days', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->string('reason')->default('');
            $t->timestamps();
        });

        Schema::create('clients', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('phone', 30)->index();
            $t->text('note')->nullable();
            $t->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedBigInteger('referrer_id')->nullable()->index();
            $t->timestamps();
        });

        Schema::create('reservations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $t->json('service_ids')->nullable();
            $t->string('service_name')->default('');
            $t->string('nom');
            $t->string('tel', 30);
            $t->dateTime('scheduled_at')->index();
            $t->unsignedInteger('duration_minutes')->nullable();
            $t->unsignedBigInteger('total_price')->nullable();
            $t->string('status', 20)->default('pending');
            $t->text('note')->nullable();
            $t->string('promo_code')->nullable();
            $t->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('gallery_photos', function (Blueprint $t) {
            $t->id();
            $t->string('path');
            $t->unsignedInteger('width')->default(0);
            $t->unsignedInteger('height')->default(0);
            $t->string('alt')->default('');
            $t->json('styles')->nullable();
            $t->unsignedInteger('position')->default(0);
            $t->boolean('is_visible')->default(true);
            $t->timestamps();
        });

        Schema::create('articles', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('slug')->unique();
            $t->string('category')->default('');
            $t->text('excerpt')->nullable();
            $t->longText('body')->nullable();
            $t->string('image')->nullable();
            $t->string('image_alt')->default('');
            $t->string('status', 20)->default('draft');
            $t->date('published_at')->nullable();
            $t->timestamps();
        });

        Schema::create('reviews', function (Blueprint $t) {
            $t->id();
            $t->string('author');
            $t->text('quote');
            $t->string('service')->default('');
            $t->string('status', 20)->default('draft');
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('messages', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20)->default('contact');
            $t->string('name')->default('');
            $t->string('email')->default('');
            $t->string('phone', 30)->default('');
            $t->string('subject')->default('');
            $t->text('message')->nullable();
            $t->string('status', 20)->default('new');
            $t->unsignedBigInteger('account_id')->nullable();
            $t->timestamps();
        });

        Schema::create('site_settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->json('value')->nullable();
            $t->timestamps();
        });

        Schema::create('packages', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->text('description')->nullable();
            $t->unsignedInteger('sessions')->default(1);
            $t->unsignedInteger('validity_days')->default(30);
            $t->unsignedBigInteger('price')->nullable();
            $t->boolean('is_active')->default(true);
            $t->boolean('show_on_site')->default(false);
            $t->timestamps();
        });

        Schema::create('package_service', function (Blueprint $t) {
            $t->foreignId('package_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->primary(['package_id', 'service_id']);
        });

        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->foreignId('package_id')->nullable()->constrained()->nullOnDelete();
            $t->string('package_name');
            $t->json('services')->nullable(); // [{id,name}] recopiés à la vente
            $t->unsignedInteger('sessions_total');
            $t->date('sold_on');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->unsignedBigInteger('amount')->default(0);
            $t->date('cancelled_on')->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
        });

        Schema::create('referral_tiers', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('referrals_required');
            $t->string('kind', 10); // percent | amount
            $t->unsignedBigInteger('value');
            $t->timestamps();
        });

        Schema::create('visits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $t->string('service_name')->default('');
            $t->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('staff_name')->default('');
            $t->unsignedBigInteger('amount')->default(0);
            $t->date('visited_on')->index();
            $t->foreignId('reservation_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('discount_amount')->nullable();
            $t->foreignId('referral_tier_id')->nullable()->constrained()->nullOnDelete();
            $t->string('payment_method', 20)->nullable();
            $t->timestamps();
        });

        Schema::create('delivery_zones', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('fee')->default(0);
            $t->string('delay')->default('');
            $t->unsignedInteger('position')->default(0);
            $t->timestamps();
        });

        Schema::create('addresses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('label')->default('');
            $t->string('recipient')->default('');
            $t->string('phone', 30)->default('');
            $t->string('city')->default('');
            $t->string('district')->default('');
            $t->text('details')->nullable();
            $t->boolean('is_default')->default(false);
            $t->timestamps();
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('number')->unique();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $t->string('status', 30)->default('pending_payment');
            $t->string('reception', 20)->default('pickup');
            $t->unsignedBigInteger('subtotal')->default(0);
            $t->unsignedBigInteger('delivery_fee')->default(0);
            $t->unsignedBigInteger('total')->default(0);
            $t->foreignId('zone_id')->nullable()->constrained('delivery_zones')->nullOnDelete();
            $t->string('zone_name')->nullable();
            $t->string('delivery_delay')->nullable();
            $t->json('delivery')->nullable();
            $t->string('payment_method', 20)->nullable();
            $t->string('client_name')->default('');
            $t->string('client_phone', 30)->default('');
            $t->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('idempotency_key')->nullable();
            $t->boolean('stock_reserved')->default(false);
            $t->dateTime('paid_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'idempotency_key']);
        });

        Schema::create('order_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');
            $t->unsignedInteger('quantity');
            $t->unsignedBigInteger('unit_price');
        });

        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('order_id')->constrained()->cascadeOnDelete();
            $t->string('provider', 30);
            $t->string('method', 20)->nullable();
            $t->string('reference')->unique(); // référence côté prestataire
            $t->unsignedBigInteger('amount');
            $t->string('status', 20)->default('pending'); // pending | succeeded | failed
            $t->string('payment_url')->nullable();
            $t->json('payload')->nullable();
            $t->timestamps();
        });

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->string('number')->unique();
            $t->date('issued_on');
            $t->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $t->string('client_name')->default('');
            $t->string('client_phone', 30)->default('');
            $t->json('lines');
            $t->unsignedBigInteger('discount')->default(0);
            $t->unsignedBigInteger('total')->default(0);
            $t->string('status', 20)->default('unpaid');
            $t->string('payment_method', 20)->nullable();
            $t->string('payment_reference')->nullable();
            $t->date('paid_on')->nullable();
            $t->json('delivery')->nullable();
            $t->text('note')->nullable();
            $t->foreignId('visit_id')->nullable()->constrained('visits')->nullOnDelete();
            $t->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['invoices', 'payments', 'order_lines', 'orders', 'addresses', 'delivery_zones', 'visits', 'referral_tiers',
            'subscriptions', 'package_service', 'packages', 'site_settings', 'messages', 'reviews', 'articles', 'gallery_photos',
            'reservations', 'clients', 'closed_days', 'opening_hours', 'products', 'service_user', 'services',
            'cache_locks', 'cache', 'personal_access_tokens', 'password_reset_tokens', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
