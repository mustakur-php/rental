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

    /**
     * MySQL ترفض حذف فهرسٍ يخدم مفتاحاً أجنبياً بـ errno 1553، وفهرس
     * (property_lease_id, status) أعلاه يخدم مفتاح property_lease_id —
     * فحذفه مباشرةً يُرفض. نُسقط المفتاح، ثم الفهارس، ثم نعيد المفتاح
     * فتُنشئ له MySQL فهرسه آلياً كما كان.
     *
     * و SQLite تمرّ على الترتيب الأول بلا شكوى لأنها تعيد بناء الجدول،
     * فبقي هذا مكسوراً على محرّك الإنتاج وحده حتى شغّلناه عليه.
     */
    public function down(): void
    {
        Schema::table('property_lease_schedules', function (Blueprint $table) {
            $table->dropForeign(['property_lease_id']);
        });

        Schema::table('property_lease_schedules', function (Blueprint $table) {
            $table->dropIndex(['due_date']);
            $table->dropIndex(['status']);
            $table->dropIndex(['due_date', 'status']);
            $table->dropIndex(['property_lease_id', 'status']);
        });

        Schema::table('property_lease_schedules', function (Blueprint $table) {
            $table->foreign('property_lease_id')
                ->references('id')->on('property_leases')
                ->cascadeOnDelete();
        });
    }
};
