<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * المستأجر في مخرَج الـ API.
 *
 * المخرَج يُبنى حقلاً حقلاً ولا يُعاد الموديل: $hidden شبكةُ أمان لا
 * عقد. فالموديل يحمل أعمدةً داخلية (البصمة، أعمدة الأرشفة، anonymized_at)
 * لا شأن للعميل بها، ولو أُضيف عمودٌ غداً لظهر في المخرَج بلا قرار. وهنا
 * لا يظهر إلا ما كُتب هنا.
 */
class TenantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'     => $this->id,
            'code'   => $this->code,
            'type'   => $this->type,
            'name'   => $this->name,
            'status' => $this->status,

            // بيانات الاتصال: تطبيق الموظفين يتّصل بالمستأجر، فهي غرضه
            'mobile' => $this->mobile,
            'email'  => $this->email,

            'nationality'             => $this->nationality,
            'company_name'            => $this->company_name,
            'commercial_registration' => $this->commercial_registration,

            // رقم الهوية لا يُفتح بـ tenants.view: تلك يملكها العارض
            // ومشرف الصيانة، وهما لا يحتاجان المعرّف. فيُشترط له ما
            // تُشترط له نسخة صاحب البيانات نفسها (CMP-03).
            'national_id' => $this->when(
                $request->user()?->can('tenants.data_subject')
                    && ($request->user()?->currentAccessToken()?->can('tenants.data_subject') ?? true),
                fn () => $this->national_id
            ),

            // الأرشفة إخفاءٌ لا إلغاء (DEC-02): العميل يحتاج أن يُميّزه
            'is_archived'   => $this->archived_at !== null,
            'is_anonymized' => $this->anonymized_at !== null,

            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
