<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * مخزن مفاتيح منع التكرار لنقاط الكتابة في الـ API.
 *
 * كان المفتاح عموداً في جدول payments، وكان ذلك يكفي ما دام للدفعة صفٌّ
 * تُعلَّق عليه. ودفعة المالك ليس لها صفّ: تُسجَّل بتعديل القسط نفسه، فلا
 * موضع للمفتاح فيها. ولا يكفي عمودٌ على القسط — طلبان متزامنان بالمفتاح
 * نفسه يُحدّثان الصفّ نفسه، وتحديثُ صفٍّ واحد مرتين لا يُخالف فريداً،
 * فيُحتسب المال مرتين والقيد صامت. الإدراج هو ما يُرفض، لا التحديث.
 *
 * وجدولٌ مشترك لا آليةٌ لكل مسار: مسلكان لمنع التكرار يعني أن ثالثاً
 * يختار أحدهما بلا سبب، ثم تتباعد الثلاثة. وهذا بعينه ما تكرّر في هذا
 * المستودع — مفردة طرق الدفع بين شاشتين، ومودال الدفعة في ثلاث نسخ.
 *
 * subject يُشير إلى ما أنشأه الطلب أو عدّله، كي تُعيد الإعادةُ الكيانَ
 * نفسه لا رسالةَ «سبق تنفيذه» التي لا يبني عليها العميل شيئاً.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();

            // تلبيدة (معرّف المستخدم|مفتاح العميل) بطول ثابت 64:
            // النصّ الخام لا يُخزَّن، والربط بصاحبه داخل التلبيدة نفسها.
            $table->string('key', 64)->unique();

            // للمساءلة لا للتفويض: التفويض محسومٌ في التلبيدة
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();

            $table->nullableMorphs('subject');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
