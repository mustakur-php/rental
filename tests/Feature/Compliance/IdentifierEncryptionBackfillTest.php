<?php

namespace Tests\Feature\Compliance;

use App\Domains\Tenant\Models\Tenant;
use App\Support\IdentifierEncryption;
use App\Support\IdentifierHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * تشفير الصفوف القائمة (الجزء الخطر في CMP-02).
 *
 * الترحيل يُشفّر بيانات موجودة فعلاً، وخطأٌ فيه لا يُعطّل شاشة بل
 * يُفقد القيم بلا استرجاع. واختبارات الترحيل المعتادة لا تمسّ هذا
 * المسار إطلاقاً لأنها تبدأ من قاعدة فارغة.
 *
 * فنُدخل الصفوف بـ DB::table مباشرةً — بنص صريح، كما كانت قبل
 * الترحيل — ثم نُشغّل المنطق نفسه الذي يُشغّله الترحيل.
 */
class IdentifierEncryptionBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_plain_rows_are_encrypted_and_hashed(): void
    {
        $this->insertPlainTenant(1, 'TEN-1', '1098765432');
        $this->insertPlainTenant(2, 'TEN-2', '2011223344');

        $count = IdentifierEncryption::encryptColumn('tenants', 'national_id', 'national_id_hash');

        $this->assertSame(2, $count);

        foreach ([1 => '1098765432', 2 => '2011223344'] as $id => $plain) {
            $row = DB::table('tenants')->where('id', $id)->first();

            $this->assertNotSame($plain, $row->national_id);
            $this->assertSame($plain, Crypt::decryptString($row->national_id));
            $this->assertSame(IdentifierHash::of($plain), $row->national_id_hash);

            // والموديل يقرؤها بعد الترحيل كما لو لم تتغيّر
            $this->assertSame($plain, Tenant::find($id)->national_id);
        }
    }

    public function test_running_it_twice_does_not_encrypt_twice(): void
    {
        // التشفير المزدوج لا يرمي خطأً: يُنتج نصاً مشفَّراً يحتوي نصاً
        // مشفَّراً، فيعود للمستخدم "eyJpdiI6..." مكان رقم هويته. ولا
        // يُكتشف إلا على الشاشة. وتشغيل ترحيل مرتين ليس فرضاً نظرياً:
        // نشرٌ متوقّف في منتصفه ثم إعادة تشغيله يفعل ذلك.
        $this->insertPlainTenant(1, 'TEN-1', '1098765432');

        IdentifierEncryption::encryptColumn('tenants', 'national_id', 'national_id_hash');
        $afterFirst = DB::table('tenants')->where('id', 1)->value('national_id');

        $second = IdentifierEncryption::encryptColumn('tenants', 'national_id', 'national_id_hash');

        $this->assertSame(0, $second, 'شُفِّرت قيمة مشفَّرة مرةً ثانية');
        $this->assertSame($afterFirst, DB::table('tenants')->where('id', 1)->value('national_id'));
        $this->assertSame('1098765432', Tenant::find(1)->national_id);
    }

    public function test_empty_and_null_values_are_left_alone(): void
    {
        $this->insertPlainTenant(1, 'TEN-1', null);
        $this->insertPlainTenant(2, 'TEN-2', '');

        $count = IdentifierEncryption::encryptColumn('tenants', 'national_id', 'national_id_hash');

        $this->assertSame(0, $count);
        $this->assertNull(DB::table('tenants')->where('id', 1)->value('national_id'));
        $this->assertSame('', DB::table('tenants')->where('id', 2)->value('national_id'));
        $this->assertNull(DB::table('tenants')->where('id', 1)->value('national_id_hash'));
    }

    public function test_the_decrypt_path_restores_the_original_values(): void
    {
        // مسار down() في الترحيل: لو لم يعمل، لصار التراجع عن النشر
        // فقداناً للبيانات لا رجوعاً عن تغيير.
        $this->insertPlainTenant(1, 'TEN-1', '1098765432');

        IdentifierEncryption::encryptColumn('tenants', 'national_id', 'national_id_hash');
        $restored = IdentifierEncryption::decryptColumn('tenants', 'national_id');

        $this->assertSame(1, $restored);
        $this->assertSame(
            '1098765432',
            DB::table('tenants')->where('id', 1)->value('national_id'),
            'لم تعد القيمة نصاً صريحاً بعد فكّ التشفير'
        );
    }

    public function test_an_owner_iban_column_without_a_hash_is_encrypted_too(): void
    {
        $leaseId = $this->insertPlainLease('SA4420000001234567891234');

        $count = IdentifierEncryption::encryptColumn('property_leases', 'owner_iban');

        $this->assertSame(1, $count);
        $this->assertSame(
            'SA4420000001234567891234',
            Crypt::decryptString(DB::table('property_leases')->where('id', $leaseId)->value('owner_iban'))
        );
    }

    // ─── التهيئة: إدخال خام يتجاوز cast التشفير ──────

    private function insertPlainTenant(int $id, string $code, ?string $nid): void
    {
        DB::table('tenants')->insert([
            'id'          => $id,
            'code'        => $code,
            'type'        => 'individual',
            'name'        => 'مستأجر '.$id,
            'status'      => 'active',
            'national_id' => $nid,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }

    private function insertPlainLease(string $iban): int
    {
        $companyId = DB::table('companies')->insertGetId([
            'code' => 'C-B', 'name' => 'شركة', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $propertyId = DB::table('properties')->insertGetId([
            'company_id' => $companyId, 'code' => 'P-B', 'name' => 'عقار',
            'type' => 'residential', 'ownership_type' => 'leased', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('property_leases')->insertGetId([
            'property_id' => $propertyId,
            'owner_name'  => 'مالك',
            'owner_iban'  => $iban,
            'start_date'  => '2026-01-01',
            'end_date'    => '2026-12-31',
            'total_amount' => 60000, 'vat_rate' => 0, 'vat_amount' => 0,
            'total_with_vat' => 60000, 'payment_cycle' => 'annually',
            'installments_count' => 1, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
