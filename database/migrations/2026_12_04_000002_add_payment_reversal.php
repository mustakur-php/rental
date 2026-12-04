<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تصحيح دفعة مسجَّلة بقيد معاكس (FIN-08).
 *
 * قرار المستخدم: القيد المعاكس لا الإلغاء. الدفعة الخطأ تبقى في
 * السجل كما سُجِّلت، وتُضاف دفعة بمبلغ سالب تُلغي أثرها المالي. فيبقى
 * السجل المحاسبي كاملاً: ما سُجِّل، ومتى صُحِّح، ولماذا — وهو ما
 * يطلبه المراجع، وما لا يتركه تعديلُ المبلغ في مكانه.
 *
 * reverses_payment_id فريد: دفعة واحدة لا تُعكَس مرتين. والقيد على
 * مستوى قاعدة البيانات لا على مستوى الفعل وحده، لأن طلبَين متوازيَين
 * قد يمرّان من فحص الفعل معاً.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('reverses_payment_id')
                ->nullable()
                ->after('payment_schedule_id')
                ->constrained('payments')
                ->restrictOnDelete();

            $table->unique('reverses_payment_id');

            $table->string('reversal_reason', 255)->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        // المفتاح الأجنبي أولاً ثم الفهرس الفريد: MySQL تحتاج فهرساً
        // على عمود المفتاح الأجنبي فترفض حذفه قبله بـ errno 1553،
        // بينما SQLite تعيد بناء الجدول فلا تمانع أي ترتيب. وهذا
        // الترتيب المقلوب مرّ خضراء على SQLite ولم يُكشف إلا على
        // محرّك الإنتاج.
        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['reverses_payment_id']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['reverses_payment_id']);
            $table->dropColumn(['reverses_payment_id', 'reversal_reason']);
        });
    }
};
