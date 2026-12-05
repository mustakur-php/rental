<?php

namespace App\Livewire\Account;

use App\Support\Api\TokenAbilities;
use Livewire\Component;

/**
 * أجهزتي: رموز الـ API الخاصة بالمستخدم نفسه، وإبطالها.
 *
 * هذه الشاشة تُغلق فجوةً فتحها إصدار الرموز: `logout` في الـ API يُلغي
 * رمز الطلب الحالي وحده — وهو صحيح بتصميمه، فلا يُعقل أن يُخرج الجوّالُ
 * اللوحيَّ معه — لكن معناه أن جهازاً مفقوداً فيه رمزٌ عمره تسعون يوماً لا
 * يُبطَل إلا من قاعدة البيانات يدوياً. بنينا الإصدار ولم نبنِ الإبطال.
 *
 * ولا حارس صلاحية على الصفحة: رؤية رموزك وإبطالها ليست صلاحيةً تُمنح
 * وتُسحب. وأيّ `permission:` هنا يعني أن موظفاً ضُيّق دوره لا يستطيع
 * إبطال جهازه المفقود — وهو عكس المقصود تماماً.
 *
 * والنطاق يأتي من العلاقة `tokens()` لا من شرطٍ مكتوب على الاستعلام:
 * `morphMany` تحمل `tokenable_id` و`tokenable_type` معاً، فلا تُنسى
 * إحداهما. وهو شرطٌ على الإبطال كما هو على العرض — الحارس في العرض
 * وحده يُسقط الحماية عند أول طلبٍ مُلفَّق، لأن معرّف الرمز يأتي من
 * المتصفح لا من الجدول.
 */
class MyDevices extends Component
{
    public function revoke(int $tokenId): void
    {
        $token = auth()->user()->tokens()->whereKey($tokenId)->first();

        // رمزٌ ليس لي: لا رسالة تُميّزه عن رمزٍ أُبطل قبل لحظات. التمييز
        // يُخبر المُجرِّب أن المعرّف قائمٌ لغيره.
        if (! $token) {
            $this->dispatch('notify', message: 'الرمز غير موجود');

            return;
        }

        $name = $token->name;
        $abilities = $token->abilities ?? [];

        $token->delete();

        activity('auth')
            ->performedOn(auth()->user())
            ->withProperties([
                'device' => $name,
                'token_id' => $tokenId,
                'abilities' => $abilities,
                'ip' => request()->ip(),
            ])
            ->log('إبطال رمز API');

        $this->dispatch('notify', message: "تم إبطال «{$name}»");
    }

    public function revokeAll(): void
    {
        $user = auth()->user();
        $tokens = $user->tokens()->get(['id', 'name']);

        if ($tokens->isEmpty()) {
            $this->dispatch('notify', message: 'لا رموز لإبطالها');

            return;
        }

        $user->tokens()->delete();

        activity('auth')
            ->performedOn($user)
            ->withProperties([
                'count' => $tokens->count(),
                'devices' => $tokens->pluck('name')->all(),
                'ip' => request()->ip(),
            ])
            ->log('إبطال كل رموز API');

        $this->dispatch('notify', message: 'تم إبطال '.$this->countTokens($tokens->count()));
    }

    /**
     * العدّ العربي ليس زينةً لغوية: «2 قدرة» و«1 رمزاً» تُقرآن كخطأٍ في
     * النظام لا كخطأٍ في الصياغة، فتُضعف الثقة بما تقوله الشاشة عن الأمان.
     * والمثنّى في العربية صيغةٌ مستقلة لا جمعٌ باثنين.
     */
    public function countAbilities(int $n): string
    {
        return match (true) {
            $n === 1 => 'قدرة واحدة',
            $n === 2 => 'قدرتان',
            $n <= 10 => "{$n} قدرات",
            default => "{$n} قدرة",
        };
    }

    public function countTokens(int $n): string
    {
        return match (true) {
            $n === 1 => 'رمزاً واحداً',
            $n === 2 => 'رمزين',
            $n <= 10 => "{$n} رموز",
            default => "{$n} رمزاً",
        };
    }

    public function staleNote(int $n): string
    {
        $count = match (true) {
            $n === 1 => 'واحدة',
            $n === 2 => 'اثنتان',
            default => (string) $n,
        };

        return "منها {$count} غير نافذة — سُحبت صلاحيتها من دورك";
    }

    public function render()
    {
        $user = auth()->user();

        // ما يملكه الحساب الآن — لا ما كان يملكه يوم أُصدر الرمز. الواجهة
        // تُقاطع الاثنين لحظة كل طلب (EnsureApiPermission)، فقدرةٌ في الرمز
        // سُحبت صلاحيتها من الدور لم تَعُد تعمل. وعرض المخزون وحده يجعل
        // المستخدم يظن أن جهازه يفعل ما لا يفعله.
        $grantable = TokenAbilities::grantableTo($user);

        $tokens = $user->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($token) use ($grantable) {
                $abilities = $token->abilities ?? [];

                $token->setAttribute('is_expired', $token->expires_at?->isPast() ?? false);
                $token->setAttribute('stale_abilities', array_values(array_diff($abilities, $grantable)));
                $token->setAttribute('is_read_only', $abilities !== [] && collect($abilities)
                    ->every(fn ($a) => str_ends_with((string) $a, '.view')));

                return $token;
            });

        return view('livewire.account.my-devices', [
            'tokens' => $tokens,
        ])->layout('layouts.app', ['title' => 'أجهزتي']);
    }
}
