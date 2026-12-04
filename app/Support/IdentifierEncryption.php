<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * تشفير عمودٍ قائم في مكانه، وفكّه.
 *
 * منفصل عن ملف الترحيل كي يكون قابلاً للاختبار: الترحيل يُشفّر صفوف
 * قاعدة بيانات فيها بيانات حقيقية، وهو أخطر ما في CMP-02 — خطأٌ فيه
 * لا يُعطّل شاشة بل يُفقد القيم بلا إمكان استرجاع. واختبارات الترحيل
 * المعتادة لا تمسّه لأنها تبدأ من قاعدة فارغة فلا صفّ لتشفيره.
 *
 * يُقرأ ويُكتب بـ DB::table لا بالموديلات: الموديل في هذه اللحظة
 * يحمل cast التشفير سلفاً، فقراءة قيمةٍ صريحة عبره ترمي استثناء فكّ
 * تشفير. ولا يُستعمَل موديل في ترحيل أصلاً، لأن الموديل يتغيّر مع
 * الزمن والترحيل يجب أن يبقى صحيحاً كما كُتب.
 */
final class IdentifierEncryption
{
    /**
     * @param  string|null  $hashColumn  عمود بصمة الفرادة، إن وُجد
     * @return int  عدد الصفوف التي شُفِّرت فعلاً
     */
    public static function encryptColumn(string $table, string $column, ?string $hashColumn = null): int
    {
        $done = 0;

        DB::table($table)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->orderBy('id')
            ->select('id', $column)
            ->chunkById(200, function ($rows) use ($table, $column, $hashColumn, &$done) {
                foreach ($rows as $row) {
                    $value = (string) $row->{$column};

                    // مشفَّرة سلفاً: التشفير المزدوج لا يُكتشف إلا عند
                    // القراءة، فيظهر نصاً مشفَّراً داخل نص مشفَّر.
                    if (self::looksEncrypted($value)) {
                        continue;
                    }

                    $update = [$column => Crypt::encryptString($value)];

                    if ($hashColumn !== null) {
                        $update[$hashColumn] = IdentifierHash::of($value);
                    }

                    DB::table($table)->where('id', $row->id)->update($update);
                    $done++;
                }
            });

        return $done;
    }

    /** @return int عدد الصفوف التي فُكّ تشفيرها */
    public static function decryptColumn(string $table, string $column): int
    {
        $done = 0;

        DB::table($table)
            ->whereNotNull($column)
            ->orderBy('id')
            ->select('id', $column)
            ->chunkById(200, function ($rows) use ($table, $column, &$done) {
                foreach ($rows as $row) {
                    $value = (string) $row->{$column};

                    if (! self::looksEncrypted($value)) {
                        continue;
                    }

                    DB::table($table)->where('id', $row->id)->update([
                        $column => Crypt::decryptString($value),
                    ]);
                    $done++;
                }
            });

        return $done;
    }

    public static function looksEncrypted(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        try {
            Crypt::decryptString($value);

            return true;
        } catch (\Throwable) {
            // ليس تشفيراً صالحاً بهذا المفتاح: إمّا نص صريح، وإمّا
            // مشفَّر بمفتاح آخر — والثانية لا يُعالجها هذا الصنف.
            return false;
        }
    }
}
