<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The front desk's lists (docs/design/front-desk-module.md §8): where an
 * enquiry came from, who sent it, how a follow up was made, why a family
 * said no, why a visitor came, and a complaint's type and how it arrived.
 * Settings -> Lists -> Front desk; a school renames, adds and switches off
 * as it likes (ADR-017).
 *
 * Two of them drive behaviour (lookups.maps_to, LookupBehaviours): a reject
 * reason that works as OTHER asks for a note, and a visit purpose that works
 * as ADMISSION offers "Make an enquiry".
 *
 * Idempotent (insertOrIgnore). The live server gets the same in the
 * front desk update SQL (M23-39).
 */
return new class extends Migration
{
    /** @var array<string, list<array{0: string, 1: string, 2?: string}>> */
    public const LISTS = [
        'enquiry_source' => [
            ['NEWSPAPER', 'Newspaper'],
            ['SOCIAL', 'Social media'],
            ['ADVERT', 'Advertisement'],
            ['HOARDING', 'Hoarding'],
            ['WALKIN', 'Walk-in'],
            ['FRIEND', 'Friend / parent'],
            ['WEBSITE', 'School website'],
            ['OTHER', 'Other'],
        ],
        'enquiry_reference' => [
            ['OUTSIDER', 'Outsider'],
            ['STAFF', 'School staff'],
            ['PARENT', 'Current parent'],
        ],
        'followup_mode' => [
            ['PHONE', 'Phone call'],
            ['VISIT', 'Came to school'],
            ['WHATSAPP', 'WhatsApp'],
            ['SMS', 'SMS'],
            ['EMAIL', 'Email'],
        ],
        'enquiry_reject_reason' => [
            ['FEES_HIGH', 'Fees too high', 'REASON'],
            ['TOO_FAR', 'School too far', 'REASON'],
            ['SEAT_FULL', 'No seat', 'REASON'],
            ['OTHER_SCHOOL', 'Chose another school', 'REASON'],
            ['NO_REPLY', 'No reply', 'REASON'],
            ['OTHER', 'Other', 'OTHER'],
        ],
        'visit_purpose' => [
            ['ADMISSION', 'Admission', 'ADMISSION'],
            ['MEETING', 'Meeting', 'VISIT'],
            ['PARENT_MEETING', 'Parent meeting', 'VISIT'],
            ['DELIVERY', 'Delivery', 'VISIT'],
            ['INTERVIEW', 'Interview', 'VISIT'],
            ['OTHER', 'Other', 'VISIT'],
        ],
        'complaint_type' => [
            ['TRANSPORT', 'Transport'],
            ['PROPERTY', 'Property damage'],
            ['TEACHER', 'Teacher'],
            ['FEES', 'Fees'],
            ['CANTEEN', 'Canteen'],
            ['CLEANLINESS', 'Cleanliness'],
            ['OTHER', 'Other'],
        ],
        'complaint_source' => [
            ['IN_PERSON', 'In person'],
            ['PHONE', 'Phone'],
            ['LETTER', 'Letter'],
            ['APP', 'App'],
        ],
    ];

    public function up(): void
    {
        foreach (self::LISTS as $type => $rows) {
            LookupBackfill::seed($type, $rows);
        }
    }

    public function down(): void
    {
        DB::table('lookups')->where('school_id', 0)->whereIn('type', array_keys(self::LISTS))->delete();
    }
};
