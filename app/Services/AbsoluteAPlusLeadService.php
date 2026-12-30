<?php

namespace App\Services;

use App\Helpers\PhoneNumberHelper;
use App\Models\Course;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AbsoluteAPlusLeadService
{
    /**
     * @param  array{name:string,phone:string,email:string,source?:string,registration_number?:string,class?:string,stream?:string,district?:string,fields?:array<string, mixed>}  $payload
     * @return array{lead:Lead,already_exists:bool,source:LeadSource}
     */
    public function store(array $payload): array
    {
        $courseId = (int) config('services.absolute_a_plus.course_id', 39);
        $statusId = (int) config('services.absolute_a_plus.lead_status_id', 1);
        $createdBy = (int) config('services.absolute_a_plus.created_by', 1);

        $course = Course::query()->find($courseId);
        if (! $course) {
            throw ValidationException::withMessages([
                'course_id' => ['Absolute A+ course is not configured in the CRM.'],
            ]);
        }

        $status = LeadStatus::query()->find($statusId);
        if (! $status) {
            throw ValidationException::withMessages([
                'lead_status_id' => ['Untouched lead status is not configured in the CRM.'],
            ]);
        }

        $phoneParts = PhoneNumberHelper::normalizeLeadParts('91', $payload['phone']);
        if ($phoneParts['code'] === '' || $phoneParts['phone'] === '') {
            throw ValidationException::withMessages([
                'phone' => ['Please provide a valid phone number.'],
            ]);
        }

        $sourceTitle = $this->normalizeSourceTitle($payload['source'] ?? null);
        $source = $this->resolveSource($sourceTitle);

        $existing = Lead::findDuplicateByPhoneAndCourse($phoneParts['code'], $phoneParts['phone'], $courseId);
        if ($existing) {
            $this->applyAbsoluteAPlusFields($existing, $payload, $phoneParts, $source, $createdBy, false);

            return [
                'lead' => $existing->fresh(['leadSource', 'leadStatus', 'course']),
                'already_exists' => true,
                'source' => $source,
            ];
        }

        $lead = DB::transaction(function () use ($payload, $phoneParts, $course, $status, $source, $createdBy) {
            $lead = Lead::query()->create($this->leadAttributes($payload, $phoneParts, $course, $status, $source, $createdBy, true));

            LeadActivity::query()->create([
                'lead_id' => $lead->id,
                'lead_status_id' => $status->id,
                'activity_type' => 'lead_created',
                'description' => $this->activityDescription($payload, $source->title),
                'remarks' => $this->remarks($payload, $source->title),
                'created_by' => $createdBy,
                'updated_by' => $createdBy,
            ]);

            return $lead;
        });

        return [
            'lead' => $lead->load(['leadSource', 'leadStatus', 'course']),
            'already_exists' => false,
            'source' => $source,
        ];
    }

    public function normalizeSourceTitle(?string $source): string
    {
        $title = trim((string) $source);

        if ($title === '' || in_array(strtolower($title), ['website', 'organic / direct', 'organic/direct', 'direct'], true)) {
            return (string) config('services.absolute_a_plus.website_source', 'aplus-website');
        }

        return mb_substr($title, 0, 150);
    }

    /**
     * @param  array{code:string,phone:string}  $phoneParts
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function leadAttributes(array $payload, array $phoneParts, Course $course, LeadStatus $status, LeadSource $source, int $createdBy, bool $creating): array
    {
        $attributes = [
            'title' => $payload['name'],
            'phone' => $phoneParts['phone'],
            'code' => $phoneParts['code'],
            'whatsapp' => $phoneParts['phone'],
            'whatsapp_code' => $phoneParts['code'],
            'email' => strtolower($payload['email']),
            'qualification' => $this->qualification($payload),
            'place' => $this->nullableString($payload['district'] ?? null),
            'remarks' => $this->remarks($payload, $source->title),
            'updated_by' => $createdBy,
        ];

        if ($creating) {
            $attributes += [
                'course_id' => $course->id,
                'lead_status_id' => $status->id,
                'lead_source_id' => $source->id,
                'interest_status' => $status->interest_status,
                'telecaller_id' => null,
                'team_id' => null,
                'created_by' => $createdBy,
                'first_created_at' => now(),
                'first_lead_source_id' => $source->id,
                'first_lead_course_id' => $course->id,
                'first_lead_status_id' => $status->id,
                'is_converted' => 0,
                'is_b2b' => 0,
            ];
        } elseif (! $creating) {
            $attributes['lead_source_id'] = $source->id;
        }

        if (Schema::hasColumn('leads', 'is_from_absolute_aplus')) {
            $attributes['is_from_absolute_aplus'] = 1;
        }

        return $attributes;
    }

    /**
     * @param  array{code:string,phone:string}  $phoneParts
     * @param  array<string, mixed>  $payload
     */
    private function applyAbsoluteAPlusFields(Lead $lead, array $payload, array $phoneParts, LeadSource $source, int $updatedBy, bool $creating): void
    {
        $course = $lead->course ?: Course::query()->find((int) config('services.absolute_a_plus.course_id', 39));
        $status = $lead->leadStatus ?: LeadStatus::query()->find((int) config('services.absolute_a_plus.lead_status_id', 1));

        if (! $course || ! $status) {
            return;
        }

        $before = $lead->only(['title', 'email', 'qualification', 'place', 'remarks', 'lead_source_id']);
        $lead->forceFill($this->leadAttributes($payload, $phoneParts, $course, $status, $source, $updatedBy, $creating))->save();

        $changed = array_keys(array_filter(
            $lead->only(array_keys($before)),
            fn ($value, $key) => (string) $value !== (string) ($before[$key] ?? ''),
            ARRAY_FILTER_USE_BOTH
        ));

        if ($changed === []) {
            return;
        }

        LeadActivity::query()->create([
            'lead_id' => $lead->id,
            'lead_status_id' => $lead->lead_status_id,
            'activity_type' => 'lead_updated',
            'description' => 'Absolute A+ registration details updated. '.$this->activityDescription($payload, $source->title),
            'remarks' => $this->remarks($payload, $source->title),
            'created_by' => $updatedBy,
            'updated_by' => $updatedBy,
        ]);
    }

    private function resolveSource(string $title): LeadSource
    {
        $source = LeadSource::withTrashed()
            ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
            ->orderBy('id')
            ->first();

        if ($source) {
            if ($source->trashed()) {
                $source->restore();
            }

            if (! $source->is_active) {
                $source->update(['is_active' => true]);
            }

            return $source;
        }

        $source = LeadSource::query()->create([
            'title' => $title,
            'description' => 'Created automatically from Absolute A+ registration',
            'is_active' => true,
        ]);

        Cache::forget('lead_sources_list');

        return $source;
    }

    /** @param  array<string, mixed>  $payload */
    private function qualification(array $payload): ?string
    {
        $class = $this->nullableString($payload['class'] ?? null);
        $stream = $this->nullableString($payload['stream'] ?? null);

        if ($class && $stream && strcasecmp($stream, $class) !== 0 && strcasecmp($stream, 'SSLC') !== 0) {
            return mb_substr($class.' - '.$stream, 0, 150);
        }

        return $class ? mb_substr($class, 0, 150) : null;
    }

    /** @param  array<string, mixed>  $payload */
    private function activityDescription(array $payload, string $sourceTitle): string
    {
        $parts = ['Lead created from Absolute A+'];
        $parts[] = 'Source: '.$sourceTitle;

        if (! empty($payload['registration_number'])) {
            $parts[] = 'Registration: '.$payload['registration_number'];
        }

        if (! empty($payload['class'])) {
            $parts[] = 'Class: '.$payload['class'];
        }

        if (! empty($payload['stream']) && strcasecmp((string) $payload['stream'], 'SSLC') !== 0) {
            $parts[] = 'Stream: '.$payload['stream'];
        }

        if (! empty($payload['district'])) {
            $parts[] = 'District: '.$payload['district'];
        }

        return implode('. ', $parts).'.';
    }

    /** @param  array<string, mixed>  $payload */
    private function remarks(array $payload, string $sourceTitle): string
    {
        $bits = ['Absolute A+ registration', 'Source: '.$sourceTitle];

        if (! empty($payload['registration_number'])) {
            $bits[] = 'Registration: '.$payload['registration_number'];
        }

        if (! empty($payload['class'])) {
            $bits[] = 'Class: '.$payload['class'];
        }

        if (! empty($payload['stream']) && strcasecmp((string) $payload['stream'], 'SSLC') !== 0) {
            $bits[] = 'Stream: '.$payload['stream'];
        }

        if (! empty($payload['district'])) {
            $bits[] = 'District: '.$payload['district'];
        }

        foreach ($this->customFields($payload) as $label => $value) {
            $bits[] = $label.': '.$value;
        }

        return implode(' | ', $bits);
    }

    /** @param  array<string, mixed>  $payload
     *  @return array<string, string>
     */
    private function customFields(array $payload): array
    {
        $fields = $payload['fields'] ?? [];
        if (! is_array($fields)) {
            return [];
        }

        $out = [];
        foreach ($fields as $label => $value) {
            $text = is_array($value) ? implode(', ', array_filter(array_map('strval', $value))) : trim((string) $value);
            if ($text === '') {
                continue;
            }
            $out[mb_substr(trim((string) $label), 0, 80)] = mb_substr($text, 0, 200);
        }

        return $out;
    }

    private function nullableString(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' || $text === '—' ? null : $text;
    }
}
