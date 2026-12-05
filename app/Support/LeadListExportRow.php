<?php

namespace App\Support;

use App\Helpers\PhoneNumberHelper;
use App\Models\Lead;

class LeadListExportRow
{
    /**
     * Columns shown on the leads list, plus the lead id.
     *
     * @return array<int, string>
     */
    public static function headings(): array
    {
        return [
            'S.No',
            'Lead ID',
            'Registration Details',
            'Created At',
            'First Created At',
            'Type',
            'Team',
            'Name',
            'Profile',
            'Phone',
            'Email',
            'Status',
            'Interest',
            'Rating',
            'Source',
            'Course',
            'Telecaller',
            'Place',
            'Followup Date',
            'Last Reason',
            'Remarks',
            'Marketing Remarks',
            'Date',
            'Time',
            'Converted',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function map(Lead $lead, int $serial): array
    {
        return [
            (string) $serial,
            (string) $lead->id,
            self::registration($lead),
            $lead->created_at ? $lead->created_at->format('d-m-Y h:i A') : '-',
            $lead->first_created_at ? $lead->first_created_at->format('d-m-Y h:i A') : '-',
            ((int) ($lead->is_b2b ?? 0) === 1) ? 'B2B' : 'In House',
            self::team($lead),
            $lead->title ?: '-',
            self::profile($lead),
            PhoneNumberHelper::display($lead->code, $lead->phone),
            self::text($lead->email),
            $lead->leadStatus?->title ?: '-',
            self::interest($lead->interest_status),
            $lead->rating ? ($lead->rating.'/10') : 'Not Rated',
            $lead->leadSource?->title ?: '-',
            $lead->course?->title ?: '-',
            $lead->telecaller?->name ?: 'Unassigned',
            self::text($lead->place),
            $lead->followup_date ? $lead->followup_date->format('M d, Y') : '-',
            self::lastReason($lead),
            self::text($lead->remarks),
            self::text($lead->marketing_remarks),
            $lead->created_at ? $lead->created_at->format('M d, Y') : '-',
            $lead->created_at ? $lead->created_at->format('h:i A') : '-',
            ((int) ($lead->is_converted ?? 0) === 1) ? 'Yes' : 'No',
        ];
    }

    private static function text(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));

        return $text !== '' ? $text : '-';
    }

    private static function team(Lead $lead): string
    {
        $team = $lead->team?->name ?: $lead->telecaller?->team?->name;

        return self::text($team);
    }

    private static function interest(mixed $interest): string
    {
        return match ((int) $interest) {
            1 => 'Hot',
            2 => 'Warm',
            3 => 'Cold',
            default => $interest ? 'Cold' : 'Not Set',
        };
    }

    private static function profile(Lead $lead): string
    {
        $fields = [
            'title' => 'Name',
            'gender' => 'Gender',
            'age' => 'Age',
            'phone' => 'Phone',
            'code' => 'Country Code',
            'whatsapp' => 'WhatsApp',
            'whatsapp_code' => 'WhatsApp Code',
            'email' => 'Email',
            'qualification' => 'Qualification',
            'country_id' => 'Country',
            'interest_status' => 'Interest Status',
            'lead_status_id' => 'Lead Status',
            'lead_source_id' => 'Lead Source',
            'address' => 'Address',
            'telecaller_id' => 'Telecaller',
            'team_id' => 'Team',
            'place' => 'Place',
        ];

        $completed = 0;
        $missing = [];
        foreach ($fields as $field => $label) {
            if (! empty($lead->{$field})) {
                $completed++;
            } else {
                $missing[] = $label;
            }
        }

        $percent = (int) round(($completed / count($fields)) * 100);
        if ($percent === 100) {
            return '100% Complete';
        }

        return $percent.'% Missing: '.implode(', ', $missing);
    }

    private static function lastReason(Lead $lead): string
    {
        return self::text($lead->latestReasonActivity?->reason);
    }

    private static function registration(Lead $lead): string
    {
        if ($lead->studentDetails) {
            $detail = $lead->studentDetails;
            $parts = ['Form Submitted'];
            $course = $detail->course?->title;
            if ($course) {
                $parts[] = $course;
            }

            $documents = $detail->getDocumentVerificationStatus();
            if ($documents === 'verified') {
                $parts[] = 'Documents Verified';
            } elseif ($documents === 'pending') {
                $parts[] = 'Documents Pending';
            }

            if ($detail->status) {
                $parts[] = ucfirst((string) $detail->status);
                if (in_array($detail->status, ['approved', 'rejected'], true) && $detail->reviewed_at) {
                    $label = $detail->status === 'approved' ? 'Approved' : 'Rejected';
                    $parts[] = $label.' on '.$detail->reviewed_at->format('M d, Y h:i A');
                }
            }

            return implode(' | ', $parts);
        }

        if ($lead->plusTwoFollowUpQuestionnaire) {
            $submitted = $lead->plusTwoFollowUpQuestionnaire->created_at
                ? $lead->plusTwoFollowUpQuestionnaire->created_at->format('M d, Y h:i A')
                : '-';

            return 'Questionnaire Submitted | Plus Two Follow-Up | Submitted on '.$submitted;
        }

        return 'Not Submitted';
    }
}
