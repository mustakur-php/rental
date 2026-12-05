<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Domains\Payment\Actions\RegisterPaymentAction;
use App\Domains\Payment\Actions\ReversePaymentAction;
use App\Domains\Payment\Models\Payment;
use App\Enums\PaymentMethod;
use App\Http\Resources\Api\V1\PaymentResource;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentController extends ApiController
{
    public function index(Request $request)
    {
        $query = Payment::query()
            ->when($request->filled('contract_id'), fn ($q) => $q->where('contract_id', $request->integer('contract_id')))
            ->when($request->filled('tenant_id'), fn ($q) => $q->where('tenant_id', $request->integer('tenant_id')))
            ->when($request->filled('property_id'), fn ($q) => $q->where('property_id', $request->integer('property_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('payment_date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('payment_date', '<=', $request->string('to')))
            ->orderByDesc('payment_date');

        // الدفعات لا تُؤرشف: لا عمود archived_at فيها، فلا فلتر أرشفة
        return $this->paginated($request, $query, PaymentResource::class);
    }

    public function show(Payment $payment)
    {
        return PaymentResource::make($payment);
    }

    /**
     * تسجيل دفعة مستأجر.
     *
     * المتحكّم لا يكتب في جدول الدفعات ولا يحسب متبقّياً: كل ذلك في
     * RegisterPaymentAction. وهذا ليس ترتيباً جمالياً — الحارس على مفردة
     * طرق الدفع (FIN-09) والقفل على القسط وذرّية التحديث كلها داخل
     * الفعل، ومتحكّمٌ يكتب بنفسه يرث منها صفراً بينما يبدو مكافئاً.
     *
     * والتحقق هنا تحقّقُ شكلٍ لا منطق: وجودُ الحقول وأنواعها. والقواعد
     * المالية تبقى في الفعل فترفع ValidationException، ولارافيل يحوّلها
     * إلى 422 برسائلها العربية كما هي.
     */
    public function store(Request $request, RegisterPaymentAction $action)
    {
        $data = $request->validate([
            'payment_schedule_id' => ['required', 'integer', 'exists:payment_schedules,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', Rule::in(PaymentMethod::values())],
            'paid_at' => ['required', 'date'],
            'reference_number' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            // إلزامي لا اختياري: اختياريٌّ يعني أن العميل الكسول يُسجّل
            // دفعةً مزدوجة عند أول انقطاعٍ في الشبكة، وهو ما سيحدث.
            // وإلزامه يُكلّف العميل سطراً واحداً ويُغلق البابَ كلّه.
            'idempotency_key' => ['required', 'string', 'min:8', 'max:64'],
        ], [
            // كل الرسائل بالعربية لا بعضها: التطبيق يعرض ما يصله كما
            // يصله، ورسالةٌ إنجليزية واحدة وسط العربية تظهر للمحاسب في
            // الميدان كعطبٍ لا كتحقّق.
            'payment_schedule_id.required' => 'الاستحقاق إلزامي.',
            'payment_schedule_id.exists' => 'الاستحقاق غير موجود.',
            'amount.required' => 'المبلغ إلزامي.',
            'amount.numeric' => 'المبلغ يجب أن يكون رقماً.',
            'amount.min' => 'المبلغ يجب أن يكون أكبر من صفر.',
            'payment_method.required' => 'طريقة الدفع إلزامية.',
            'payment_method.in' => 'طريقة الدفع غير معتمدة.',
            'paid_at.required' => 'تاريخ الدفع إلزامي.',
            'paid_at.date' => 'تاريخ الدفع غير صالح.',
            'reference_number.required' => 'رقم المرجع / الحوالة إلزامي.',
            'reference_number.max' => 'رقم المرجع يجب ألا يتجاوز 100 حرف.',
            'notes.max' => 'الملاحظة يجب ألا تتجاوز 1000 حرف.',
            'idempotency_key.required' => 'مفتاح منع التكرار إلزامي لتسجيل الدفعات.',
            'idempotency_key.min' => 'مفتاح منع التكرار قصير — 8 محارف على الأقل.',
            'idempotency_key.max' => 'مفتاح منع التكرار يجب ألا يتجاوز 64 محرفاً.',
        ]);

        $key = $this->scopedIdempotencyKey($request, $data['idempotency_key']);

        // الحارس الفعلي هو القيد الفريد أدناه لا هذا السطر: حذفُه يُبقي
        // السلوك صحيحاً تماماً — الإدراج يُرفض، والالتقاط يُعيد الدفعة
        // الأولى. وهذا تحسينٌ لا حماية، ويُقال صراحةً كي لا يُقرأ كحارسٍ
        // فيُعتمد عليه وحده يوماً ما.
        //
        // وقيمته أن الإعادة — وهي الحالة المتوقَّعة من جوّالٍ على شبكة
        // متقطّعة — تُكلّف قراءةً مفهرسة واحدة بدل معاملةٍ كاملة تقفل
        // صفّ القسط ثم تُدرج إدراجاً فاشلاً ثم تتراجع.
        if ($existing = Payment::where('idempotency_key', $key)->first()) {
            return $this->replay($existing);
        }

        try {
            $payment = $action->execute([
                'payment_schedule_id' => $data['payment_schedule_id'],
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'paid_at' => $data['paid_at'],
                'reference_number' => $data['reference_number'],
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $key,
            ]);
        } catch (QueryException $e) {
            // طلبٌ موازٍ سبقنا بالمفتاح نفسه. لا نفحص رمز الخطأ لأنه
            // يختلف بين MySQL و SQLite: نسأل الجدول، فإن وُجدت الدفعة
            // فالسباق هو التفسير؛ وإلا فالخطأ شيءٌ آخر ولا نبتلعه.
            if ($raced = Payment::where('idempotency_key', $key)->first()) {
                return $this->replay($raced);
            }

            throw $e;
        }

        return PaymentResource::make($payment)
            ->additional(['replayed' => false])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * تصحيح دفعة بقيد معاكس (FIN-08).
     *
     * لا تُحذف الدفعة ولا يُعدَّل مبلغها: تُضاف دفعةٌ سالبة تُلغي أثرها،
     * فيبقى في السجل ما سُجِّل ومتى صُحِّح ولماذا. والسبب إلزامي في الفعل
     * نفسه، فلا تمرّ تسويةٌ بلا تفسير.
     *
     * ولا مفتاح منع تكرار هنا: reverses_payment_id فريد في قاعدة البيانات،
     * فدفعةٌ واحدة لا تُعكَس مرتين مهما أُعيد الطلب. القيد القائم يؤدّي
     * الغرض، وإضافة مفتاحٍ ثانٍ تُوهم بحمايةٍ مستقلة وهي المعنى نفسه.
     */
    public function reverse(Request $request, Payment $payment, ReversePaymentAction $action)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ], [
            'reason.required' => 'سبب التصحيح إلزامي.',
            'reason.max' => 'سبب التصحيح يجب ألا يتجاوز 255 حرفاً.',
        ]);

        $reversal = $action->execute($payment->id, $data['reason']);

        return PaymentResource::make($reversal)
            ->response()
            ->setStatusCode(201);
    }

    /**
     * الإعادة تُرجع 200 لا 201: العميل يحتاج أن يُفرّق بين «سُجّلت الآن»
     * و«كانت مسجّلة»، وإلا عدّ كل إعادةِ إرسالٍ دفعةً جديدة في واجهته.
     */
    private function replay(Payment $payment)
    {
        return PaymentResource::make($payment)
            ->additional(['replayed' => true])
            ->response()
            ->setStatusCode(200);
    }

    /**
     * المفتاح مربوطٌ بصاحبه: «invoice-7» من موظفَين مختلفَين طلبان
     * مختلفان، وتصادمهما كان سيُعيد لأحدهما دفعة الآخر — وهي دفعةٌ على
     * عقدٍ قد لا يملك حتى رؤيته.
     */
    private function scopedIdempotencyKey(Request $request, string $key): string
    {
        return hash('sha256', $request->user()->id.'|'.$key);
    }
}
