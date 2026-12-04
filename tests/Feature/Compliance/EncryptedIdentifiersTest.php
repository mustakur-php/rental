<?php

namespace Tests\Feature\Compliance;

use App\Domains\Company\Models\Company;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Tenant\Models\Tenant;
use App\Livewire\Tenants\TenantIndex;
use App\Support\IdentifierHash;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * رقم الهوية و IBAN المالك كانا بنص صريح في قاعدة البيانات (CMP-02).
 *
 * نسخةٌ من القاعدة — نسخة احتياطية مسروقة، قرص مُستبدل، أو تطبيق مجاور
 * يقرأ .env ويتصل بها (SEC-09) — تُسلّم هويات المستأجرين وحسابات
 * الملاك البنكية كما هي.
 *
 * والتشفير لا يكفي وحده: الحقل المشفَّر يعود نصاً صريحاً في أول مكان
 * يُقرأ فيه بـ cast ثم يُكتب في جدول آخر. وهنا جدولان كذلك: سجل
 * الحركات (activity_log) الذي يُسجّل كل حقول fillable، ومرشّح البحث.
 * فهذه الاختبارات تحرس المسارات الثلاثة لا العمود وحده.
 */
class EncryptedIdentifiersTest extends TestCase
{
    use RefreshDatabase;

    private const NID = '1098765432';
    private const IBAN = 'SA4420000001234567891234';

    // ─── الهوية: ذهاب وعودة، والمخزَّن مشفَّر ─────────

    public function test_a_national_id_round_trips_through_the_model(): void
    {
        $tenant = $this->makeTenant(self::NID);

        $this->assertSame(self::NID, $tenant->fresh()->national_id);
    }

    public function test_the_stored_national_id_is_not_readable(): void
    {
        $tenant = $this->makeTenant(self::NID);

        $raw = DB::table('tenants')->where('id', $tenant->id)->value('national_id');

        $this->assertNotSame(self::NID, $raw, 'رقم الهوية مخزَّن بنص صريح');
        $this->assertStringNotContainsString(self::NID, (string) $raw);
        $this->assertSame(self::NID, Crypt::decryptString($raw), 'المخزَّن ليس تشفيراً صالحاً للقيمة');
    }

    public function test_the_stored_owner_iban_is_not_readable(): void
    {
        $lease = $this->makeLease(self::IBAN);

        $raw = DB::table('property_leases')->where('id', $lease->id)->value('owner_iban');

        $this->assertSame(self::IBAN, $lease->fresh()->owner_iban);
        $this->assertNotSame(self::IBAN, $raw, 'الآيبان مخزَّن بنص صريح');
        $this->assertSame(self::IBAN, Crypt::decryptString($raw));
    }

    public function test_a_null_identifier_stays_null_and_is_not_encrypted(): void
    {
        // قيمة فارغة مشفَّرة ليست فارغة: تصير نصاً طويلاً غير فارغ،
        // فتنكسر كل فحوص whereNull و empty() في النظام.
        $tenant = $this->makeTenant(null);

        $this->assertNull($tenant->fresh()->national_id);
        $this->assertNull(DB::table('tenants')->where('id', $tenant->id)->value('national_id'));
        $this->assertNull(DB::table('tenants')->where('id', $tenant->id)->value('national_id_hash'));
    }

    // ─── سجل الحركات لا يُفلت النص الصريح ────────────

    public function test_the_activity_log_never_holds_a_plain_national_id(): void
    {
        // LogsModelActivity يستعمل logFillable()، و national_id من
        // fillable. و Eloquent يفكّ التشفير عند القراءة، فالقيمة التي
        // يراها الـ logger هي النص الصريح: جدولٌ آخر غير مشفَّر يحمل
        // ما شفّرناه، ويُعرض في شاشة سجل الحركات بلا أي صلاحية خاصة.
        $tenant = $this->makeTenant(self::NID);
        $tenant->update(['national_id' => '2011223344', 'name' => 'اسم جديد']);

        $logged = $this->loggedProperties();

        $this->assertStringNotContainsString(self::NID, $logged, 'النص الصريح للهوية في سجل الحركات');
        $this->assertStringNotContainsString('2011223344', $logged, 'الهوية الجديدة في سجل الحركات');
        $this->assertStringContainsString('اسم جديد', $logged, 'توقّف تسجيل الحركات أصلاً — الاختبار صار فارغاً');
    }

    public function test_the_activity_log_never_holds_a_plain_owner_iban(): void
    {
        $lease = $this->makeLease(self::IBAN);
        $lease->update(['owner_iban' => 'SA9999999999999999999999', 'owner_name' => 'مالك جديد']);

        $logged = $this->loggedProperties();

        $this->assertStringNotContainsString(self::IBAN, $logged, 'النص الصريح للآيبان في سجل الحركات');
        $this->assertStringNotContainsString('SA9999999999999999999999', $logged);
        $this->assertStringContainsString('مالك جديد', $logged, 'توقّف تسجيل الحركات أصلاً');
    }

    public function test_saving_a_partially_selected_tenant_does_not_wipe_its_hash(): void
    {
        // صفٌّ جُلب بـ select لا يشمل national_id: قراءة الخاصية منه
        // تعيد null. فحسابُ البصمة بلا شرط كان سيكتب null فوق البصمة
        // الصحيحة، فيضيع قيد الفرادة على ذلك المستأجر بصمت — ورقمه
        // يصير قابلاً لإعادة الاستخدام لمستأجر آخر.
        $tenant     = $this->makeTenant(self::NID);
        $hashBefore = DB::table('tenants')->where('id', $tenant->id)->value('national_id_hash');

        $this->assertNotNull($hashBefore);

        $partial = Tenant::query()->select('id', 'name', 'status')->find($tenant->id);
        $partial->status = 'inactive';
        $partial->save();

        $this->assertSame(
            $hashBefore,
            DB::table('tenants')->where('id', $tenant->id)->value('national_id_hash'),
            'مُسحت بصمة الفرادة بحفظِ صفٍّ لم يُجلب فيه رقم الهوية'
        );
        $this->assertSame(self::NID, $tenant->fresh()->national_id);
    }

    // ─── البصمة مفتاحية لا مجرَّدة ───────────────────

    public function test_the_identifier_hash_is_keyed_not_a_bare_digest(): void
    {
        // رقم الهوية السعودي عشر خانات تبدأ بـ 1 أو 2: نحو ملياري
        // احتمال، تُستنفَد بالقوة الغاشمة في دقائق على بطاقة واحدة.
        // فبصمة sha256 مجرَّدة تُعيد كل الهويات لمن يحصل على القاعدة،
        // ويصير التشفير بلا قيمة لأن البصمة بجواره في الصف نفسه.
        //
        // بقية الاختبارات تقارن البصمة بـ IdentifierHash::of نفسها،
        // أي تطابقاً تحصيل حاصل يمرّ على أي تنفيذ. هذا التأكيد هو
        // الوحيد الذي يُسقط البصمة غير المفتاحية.
        $this->assertNotSame(
            hash('sha256', self::NID),
            IdentifierHash::of(self::NID),
            'البصمة sha256 مجرَّدة — تُستنفَد بالقوة الغاشمة فتُعيد الهويات'
        );
    }

    public function test_the_identifier_hash_changes_with_the_application_key(): void
    {
        $withRealKey = IdentifierHash::of(self::NID);

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertNotSame(
            $withRealKey,
            IdentifierHash::of(self::NID),
            'البصمة لا تتبع المفتاح، فليست مفتاحية فعلاً'
        );
    }

    // ─── الفرادة محفوظة دون بحث ──────────────────────

    public function test_two_tenants_cannot_share_a_national_id(): void
    {
        // الفرادة قاعدة سلامة بيانات لا ميزة بحث: مستأجران بنفس رقم
        // الهوية خطأ إدخال يُفسد كل ربط لاحق. العمود المشفَّر لا
        // تصلح عليه قاعدة unique لأن كل تشفير يُنتج نصاً مختلفاً،
        // فالفرادة على بصمة محسوبة.
        $this->loginAsSuperAdmin();
        $this->makeTenant(self::NID);

        Livewire::test(TenantIndex::class)
            ->call('openCreateModal')
            ->set('form.type', 'individual')
            ->set('form.name', 'مستأجر آخر')
            ->set('form.status', 'active')
            ->set('form.national_id', self::NID)
            ->call('createTenant')
            ->assertHasErrors(['form.national_id']);

        $this->assertSame(1, Tenant::count(), 'أُنشئ مستأجر ثانٍ بنفس رقم الهوية');
    }

    public function test_a_tenant_keeps_its_own_national_id_when_edited(): void
    {
        $this->loginAsSuperAdmin();
        $tenant = $this->makeTenant(self::NID);

        Livewire::test(TenantIndex::class)
            ->call('openEditModal', $tenant->id)
            ->set('form.name', 'اسم محدَّث')
            ->call('updateTenant')
            ->assertHasNoErrors();

        $this->assertSame('اسم محدَّث', $tenant->fresh()->name);
        $this->assertSame(self::NID, $tenant->fresh()->national_id);
    }

    public function test_tenants_without_a_national_id_do_not_collide(): void
    {
        // بصمة الفراغ لو حُسبت لكانت واحدة لكل من لا هوية له، فيرفض
        // النظام ثاني مستأجر بلا هوية — وأكثر المستأجرين كذلك.
        $this->makeTenant(null, 'TEN-A');
        $this->makeTenant(null, 'TEN-B');
        $this->makeTenant(null, 'TEN-C');

        $this->assertSame(3, Tenant::count());
    }

    public function test_searching_tenants_no_longer_matches_a_national_id(): void
    {
        // تغيير سلوك مقصود: البحث الجزئي مستحيل على عمود مشفَّر،
        // وقرار المستخدم كان التشفير الكامل. البحث بالاسم والجوال
        // والكود يبقى، ويثبّت هذا الاختبار أن الهوية خرجت فعلاً من
        // المرشّح بدل أن تبقى تستعلم نصاً مشفَّراً فلا تطابق أبداً.
        $this->loginAsSuperAdmin();
        $this->makeTenant(self::NID, 'TEN-NID', 'صاحب الهوية');

        Livewire::test(TenantIndex::class)
            ->set('search', self::NID)
            ->assertDontSee('صاحب الهوية');

        Livewire::test(TenantIndex::class)
            ->set('search', 'صاحب الهوية')
            ->assertSee('صاحب الهوية');
    }

    // ─── التهيئة ─────────────────────────────────────

    /**
     * كل ما سُجِّل في activity_log نصّاً واحداً.
     *
     * العمود JSON يُرمِّز غير اللاتيني (ا...)، فالبحث فيه عن نص
     * عربي يفشل دائماً — ولو تُركت كذلك لصار تأكيد الرقابة الذي يُثبت
     * أن التسجيل يعمل أصلاً تأكيداً كاذباً، ومعه يصير الاختبار كله
     * بلا قيمة لأنه ينجح على سجلٍّ فارغ.
     */
    private function loggedProperties(): string
    {
        $rows = DB::table('activity_log')->pluck('properties');

        $this->assertNotEmpty($rows, 'سجل الحركات فارغ — لم يُسجَّل شيء فالاختبار لا يفحص شيئاً');

        return $rows
            ->map(fn ($json) => json_encode(json_decode((string) $json, true), JSON_UNESCAPED_UNICODE))
            ->implode(' ');
    }

    private function makeTenant(?string $nid, string $code = 'TEN-E', string $name = 'مستأجر'): Tenant
    {
        return Tenant::create([
            'code'        => $code,
            'type'        => 'individual',
            'name'        => $name,
            'status'      => 'active',
            'national_id' => $nid,
        ]);
    }

    private function makeLease(?string $iban): PropertyLease
    {
        $company  = Company::create(['code' => 'C-E', 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-E', 'name' => 'عقار',
            'type' => 'residential', 'ownership_type' => 'leased', 'status' => 'active',
        ]);

        return PropertyLease::create([
            'property_id'    => $property->id,
            'owner_name'     => 'مالك',
            'owner_iban'     => $iban,
            'start_date'     => '2026-01-01',
            'end_date'       => '2026-12-31',
            'total_amount'   => 60000,
            'vat_rate'       => 0,
            'vat_amount'     => 0,
            'total_with_vat' => 60000,
            'payment_cycle'  => 'annually',
            'installments_count' => 1,
            'status'         => 'active',
        ]);
    }
}
