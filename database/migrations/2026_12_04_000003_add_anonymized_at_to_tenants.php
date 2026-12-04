<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * علامة محو المعرّفات الشخصية (CMP-01).
 *
 * لا تكفي القيم الفارغة للدلالة على المحو: مستأجرٌ لم يُدخَل رقم
 * هويته أصلاً تبدو حقوله مثل حقول من مُحيت هويته. والفرق مهمّ —
 * الأول ما زال مستحقّاً للمراجعة والثاني انتهى أمره، وبلا هذه
 * العلامة يظهر كل من مُحي في قائمة المستحقّين إلى الأبد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('anonymized_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropIndex(['anonymized_at']);
            $table->dropColumn('anonymized_at');
        });
    }
};
