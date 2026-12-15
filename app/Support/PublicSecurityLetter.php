<?php

namespace App\Support;

use App\Models\Application;
use App\Models\Governorate;
use Illuminate\Support\Str;

final class PublicSecurityLetter
{
    /** @return array{recipient_prefix:string,recipient_name:string,subject:string,body:string} */
    public static function draft(Application $application, bool $requestApproval = false): array
    {
        $entity = $application->entity;
        $student = $entity?->registration_type === 'student';
        $metadata = $application->metadata;
        $title = self::line($application->project_name);
        $organization = self::line($student
            ? data_get($entity->metadata, 'university_name')
            : (data_get($metadata, 'producer.production_company_name') ?: $entity?->name_ar ?: $entity?->name_en));
        $producer = self::line(data_get($metadata, 'producer.producer_name') ?: $application->submittedBy?->name);
        $director = self::line(data_get($metadata, 'director.director_name'));
        $phone = self::line(data_get($metadata, 'producer.contact_mobile') ?: data_get($metadata, 'producer.contact_phone')
            ?: $entity?->phone ?: $application->submittedBy?->phone);

        $team = $student ? 'فريق تصوير طلابي' : 'فريق تصوير';
        if ($organization !== '') {
            $team .= ' من «'.$organization.'»';
        }
        if ($producer !== '') {
            $credit = match ($student ? data_get($entity->metadata, 'gender') : null) {
                'female' => 'برئاسة المنتجة',
                'male' => 'برئاسة المنتج',
                default => 'بإنتاج',
            };
            $team .= ' '.$credit.' «'.$producer.'»';
        }
        if ($director !== '') {
            $team .= ($producer !== '' ? ' وإخراج' : ' بإخراج').' «'.$director.'»';
        }

        $locations = collect(data_get($metadata, 'annex.filming_locations', []));
        $codes = $locations->pluck('governorate')->filter()->unique();
        $labels = Governorate::whereIn('code', $codes)->pluck('name_ar', 'code');
        $areas = $codes->map(fn ($code) => $labels->get($code) ?: data_get(__('app.scouting.governorate_options', [], 'ar'), $code))
            ->filter()->unique();
        $where = match ($areas->count()) {
            0 => '',
            1 => ' في محافظة '.$areas->first(),
            default => ' في محافظات '.$areas->join('، ', ' و'),
        };
        $start = $application->planned_start_date?->format('d/m/Y');
        $end = $application->planned_end_date?->format('d/m/Y');
        $when = $start && $end ? ($start === $end ? " يوم {$start}" : " خلال الفترة ما بين {$start} ولغاية {$end}") : '';
        $project = $student ? 'مشروع تخرج' : 'مشروع';
        $details = "نرجو التكرم بالعلم بأن {$team} سيقوم بتصوير {$project} بعنوان «{$title}»";
        if ($when !== '' || $where !== '') {
            $details .= '، وذلك'.$when.$where;
        }
        $details .= '، مع مراعاة عدم الاقتراب من المؤسسات والدوائر الحكومية دون الحصول على موافقات مسبقة من الجهات المعنية.';

        return [
            'recipient_prefix' => 'مديرية الأمن العام',
            'recipient_name' => 'مديرية الإعلام والشرطة المجتمعية',
            'subject' => 'تسهيل مهام التصوير لمشروع «'.Str::limit($title, 220, '…').'»',
            'body' => implode("\n\n", array_filter([
                'تحية طيبة وبعد،',
                $details,
                $requestApproval
                    ? 'نرجو التكرم بالموافقة على متطلبات التصوير الواردة في الطلب والإيعاز لمن يلزم بتسهيل مهمة الفريق.'
                    : 'كما نرجو التكرم بالإيعاز لمن يلزم بتسهيل مهمتهم وتقديم المساعدة الممكنة لإتمامها بسهولة ويسر.',
                $phone !== '' ? "للتنسيق والمزيد من المعلومات يرجى التواصل مع فريق العمل على الرقم {$phone}." : null,
                "شاكرين لكم تعاونكم،\nوتفضلوا بقبول فائق الاحترام",
                "مدير قسم خدمات الإنتاج\nبشار أبو نوار",
            ])),
        ];
    }

    private static function line(?string $value): string
    {
        return Str::squish((string) $value);
    }
}
