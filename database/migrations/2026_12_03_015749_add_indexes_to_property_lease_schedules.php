<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * جدول أقساط الملاك كان يحمل المفتاح الأساسي والمفتاح الأجنبي فقط، بينما جدول
 * أقساط المستأجرين مفهرس على due_date و status وتركيبيهما. وهذا الجدول يُستعلَم
 * بالعمودين نفسيهما من خمسة مواضع: المزامنة الساعية، تقرير الصادر، تقرير
 * المتأخرات، صفحة دفعات الملاك، ورسوم لوحة التحكم — كلها مسح كامل للجدول.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('property_lease_schedules', function (Blueprint $table) {
            $table->index('due_date');
            $table->index('status');
            $table->index(['due_date', 'status']);
            $table->index(['property_lease_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('property_lease_schedules', function (Blueprint $table) {
            $table->dropIndex(['due_date']);
            $table->dropIndex(['status']);
            $table->dropIndex(['due_date', 'status']);
            $table->dropIndex(['property_lease_id', 'status']);
        });
    }
};
