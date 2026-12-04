<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            // التنبيه مؤجَّل حتى هذا الوقت؛ بعده يعود للظهور إن بقي سببه قائماً.
            $table->timestamp('snoozed_until')->nullable()->index()->after('status');
        });
    }

    /**
     * الفهرس قبل العمود: SQLite تحذف العمود وتُبقي الفهرس معلَّقاً على
     * عمودٍ لم يعد موجوداً، فتفشل أول عملية بعدها بـ
     * «error in index notifications_snoozed_until_index after drop
     * column». كُشف بتشغيل الترحيلات نزولاً في CI.
     */
    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['snoozed_until']);
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('snoozed_until');
        });
    }
};
