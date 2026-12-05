<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * مفتاح منع التكرار لتسجيل الدفعات عبر الـ API.
 *
 * الشاشة تُسجّل الدفعة بنقرةٍ واحدة من متصفحٍ على شبكةٍ ثابتة، والتطبيق
 * يُسجّلها من جوّالٍ في الميدان. والجوّال يُعيد إرسال الطلب حين ينقطع
 * الرد قبل وصوله — فالعميل لا يعرف إن كانت الدفعة سُجّلت أم لا، وأمْنُ
 * الإعادة هو السلوك الصحيح في كل مكتبة HTTP. ومن غير مفتاح، إعادةُ
 * إرسالٍ واحدة تعني دفعةً مزدوجة في السجل المالي: قسطٌ يظهر مدفوعاً
 * مرتين، وفرقٌ لا يُكتشف إلا عند المطابقة البنكية.
 *
 * الفريد على مستوى قاعدة البيانات لا على مستوى الفحص: طلبان متوازيان
 * بالمفتاح نفسه يمرّان من «هل سُجّلت؟» معاً، فالقيد هو ما يمنع الثاني
 * فعلاً، والمتحكّم يلتقط الرفض ويُعيد الدفعة الأولى.
 *
 * والمخزَّن تلبيدة (userId|key) لا المفتاح الخام: مفتاحان متطابقان من
 * موظفَين مختلفَين ليسا الطلب نفسه، وتصادمهما كان سيُعيد لأحدهما دفعةَ
 * الآخر. والتلبيدة ثابتة الطول 64 محرفاً، فلا يتسرّب نصّ العميل إلى
 * الجدول أصلاً.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable()->after('code');
            $table->unique('idempotency_key');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
    }
};
