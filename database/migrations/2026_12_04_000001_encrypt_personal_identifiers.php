<?php

use App\Support\IdentifierEncryption;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تشفير رقم هوية المستأجر و IBAN المالك في مكانهما (CMP-02).
 *
 * ثلاثة تغييرات بنيوية تلزم قبل التشفير:
 *
 * ① نوع العمود. النص المشفَّر أطول من الأصل بكثير (قيمة من عشر
 *    خانات تصير نحو 200 حرفاً بعد التشفير والتوقيع والترميز)،
 *    و string(80) و string(50) يبتران الناتج فيصير فكّ التشفير
 *    مستحيلاً — وذلك فقدان بيانات صامت لا خطأ ظاهر.
 *
 * ② الفهرس على national_id يُحذف: فهرسة نص مشفَّر لا تُسرّع شيئاً
 *    لأن لا بحث عليه، وتُضاعف حجم الصف بلا مقابل.
 *
 * ③ عمود بصمة للفرادة. قاعدة unique لا تعمل على عمود مشفَّر، والشرح
 *    في App\Support\IdentifierHash.
 *
 * ثم تُشفَّر الصفوف القائمة. منطق ذلك في IdentifierEncryption كي
 * يكون مختبَراً: اختبارات الترحيل تبدأ من قاعدة فارغة فلا تمسّه.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropIndex(['national_id']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->text('national_id')->nullable()->change();
            $table->string('national_id_hash', 64)->nullable();
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->unique('national_id_hash');
        });

        Schema::table('property_leases', function (Blueprint $table) {
            $table->text('owner_iban')->nullable()->change();
        });

        IdentifierEncryption::encryptColumn('tenants', 'national_id', 'national_id_hash');
        IdentifierEncryption::encryptColumn('property_leases', 'owner_iban');
    }

    public function down(): void
    {
        // يُفكّ التشفير قبل تضييق العمود: القيمة المشفَّرة أطول من
        // string(80) فتُبتر عند التحويل ولا تعود تُفكّ أبداً.
        IdentifierEncryption::decryptColumn('tenants', 'national_id');
        IdentifierEncryption::decryptColumn('property_leases', 'owner_iban');

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropUnique(['national_id_hash']);
            $table->dropColumn('national_id_hash');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->string('national_id', 80)->nullable()->change();
            $table->index('national_id');
        });

        Schema::table('property_leases', function (Blueprint $table) {
            $table->string('owner_iban', 50)->nullable()->change();
        });
    }
};
