<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Banks: a school list (Settings -> Lists -> Accounts -> Banks), picked on a
 * cheque from a searchable dropdown, with "+ Add" for one that is missing
 * (owner, 2026-10-11: "all india banks ka name add kardo ... new bank name
 * add vi kar paye").
 *
 * Starting values: the public sector, private, small finance, payments and
 * regional rural banks, the larger foreign and co-operative banks - as the
 * RBI lists them in 2026. A school renames, adds and switches off as it
 * likes (ADR-017).
 *
 * Everywhere a bank is picked - cheques, fee receipts, bank ledgers, staff
 * bank details, and the payroll line's copy of them - the record holds
 * `bank_id`, and the name shown is always the list's, so renaming a bank
 * once renames it everywhere (owner, 2026-10-11). The old `bank_name`
 * columns stay (a live database is never dropped from) but nothing reads
 * or writes them any more: every name already typed is moved onto the
 * list here - matched to a bank above, or added as that school's own.
 *
 * Idempotent: insertOrIgnore, hasColumn, and only rows without a bank_id.
 * The live server gets the same as database/updates/banks-2026-10-11.sql.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string}> code, name */
    public const BANKS = [
        // Public sector
        ['SBI', 'State Bank of India'],
        ['PNB', 'Punjab National Bank'],
        ['BOB', 'Bank of Baroda'],
        ['CANARA', 'Canara Bank'],
        ['UNION', 'Union Bank of India'],
        ['BOI', 'Bank of India'],
        ['INDIAN', 'Indian Bank'],
        ['CENTRAL', 'Central Bank of India'],
        ['IOB', 'Indian Overseas Bank'],
        ['UCO', 'UCO Bank'],
        ['BOM', 'Bank of Maharashtra'],
        ['PSB', 'Punjab & Sind Bank'],
        // Private sector
        ['HDFC', 'HDFC Bank'],
        ['ICICI', 'ICICI Bank'],
        ['AXIS', 'Axis Bank'],
        ['KOTAK', 'Kotak Mahindra Bank'],
        ['INDUSIND', 'IndusInd Bank'],
        ['YES', 'Yes Bank'],
        ['IDBI', 'IDBI Bank'],
        ['IDFCFIRST', 'IDFC FIRST Bank'],
        ['BANDHAN', 'Bandhan Bank'],
        ['FEDERAL', 'Federal Bank'],
        ['RBL', 'RBL Bank'],
        ['SIB', 'South Indian Bank'],
        ['KARNATAKA', 'Karnataka Bank'],
        ['KVB', 'Karur Vysya Bank'],
        ['CUB', 'City Union Bank'],
        ['TMB', 'Tamilnad Mercantile Bank'],
        ['JKB', 'Jammu & Kashmir Bank'],
        ['DCB', 'DCB Bank'],
        ['CSB', 'CSB Bank'],
        ['DHANLAXMI', 'Dhanlaxmi Bank'],
        ['NAINITAL', 'Nainital Bank'],
        // Small finance banks
        ['AUSFB', 'AU Small Finance Bank'],
        ['EQUITAS', 'Equitas Small Finance Bank'],
        ['UJJIVAN', 'Ujjivan Small Finance Bank'],
        ['JANA', 'Jana Small Finance Bank'],
        ['SURYODAY', 'Suryoday Small Finance Bank'],
        ['UTKARSH', 'Utkarsh Small Finance Bank'],
        ['ESAF', 'ESAF Small Finance Bank'],
        ['CAPITALSFB', 'Capital Small Finance Bank'],
        ['NESFB', 'North East Small Finance Bank'],
        ['SHIVALIK', 'Shivalik Small Finance Bank'],
        ['UNITY', 'Unity Small Finance Bank'],
        // Payments banks
        ['IPPB', 'India Post Payments Bank'],
        ['AIRTELPB', 'Airtel Payments Bank'],
        ['FINOPB', 'Fino Payments Bank'],
        ['JIOPB', 'Jio Payments Bank'],
        ['NSDLPB', 'NSDL Payments Bank'],
        ['PAYTMPB', 'Paytm Payments Bank'],
        // Regional rural banks (one per state since May 2025)
        ['APGB', 'Andhra Pradesh Grameena Bank'],
        ['APRB', 'Arunachal Pradesh Rural Bank'],
        ['AGVB', 'Assam Gramin Vikash Bank'],
        ['BGB', 'Bihar Gramin Bank'],
        ['CRGB', 'Chhattisgarh Rajya Gramin Bank'],
        ['GGB', 'Gujarat Gramin Bank'],
        ['SHGB', 'Sarva Haryana Gramin Bank'],
        ['HPGB', 'Himachal Pradesh Gramin Bank'],
        ['JKGB', 'J&K Grameen Bank'],
        ['JRGB', 'Jharkhand Rajya Gramin Bank'],
        ['KAGB', 'Karnataka Grameena Bank'],
        ['KEGB', 'Kerala Gramin Bank'],
        ['MPGB', 'Madhya Pradesh Gramin Bank'],
        ['MAHAGB', 'Maharashtra Gramin Bank'],
        ['MANIPURRB', 'Manipur Rural Bank'],
        ['MEGHALAYARB', 'Meghalaya Rural Bank'],
        ['MIZORAMRB', 'Mizoram Rural Bank'],
        ['NAGALANDRB', 'Nagaland Rural Bank'],
        ['OGB', 'Odisha Grameen Bank'],
        ['PBGB', 'Puduvai Bharathiar Grama Bank'],
        ['PUNJABGB', 'Punjab Gramin Bank'],
        ['RAJGB', 'Rajasthan Gramin Bank'],
        ['TNGB', 'Tamil Nadu Grama Bank'],
        ['TGB', 'Telangana Grameena Bank'],
        ['TRIPURAGB', 'Tripura Gramin Bank'],
        ['UPGB', 'Uttar Pradesh Gramin Bank'],
        ['UKGB', 'Uttarakhand Gramin Bank'],
        ['WBGB', 'West Bengal Gramin Bank'],
        // Foreign banks
        ['SCB', 'Standard Chartered Bank'],
        ['HSBC', 'HSBC Bank'],
        ['CITI', 'Citibank'],
        ['DBS', 'DBS Bank India'],
        ['DEUTSCHE', 'Deutsche Bank'],
        ['BARCLAYS', 'Barclays Bank'],
        ['BOFA', 'Bank of America'],
        ['JPMORGAN', 'JPMorgan Chase Bank'],
        ['BNP', 'BNP Paribas'],
        ['MUFG', 'MUFG Bank'],
        ['SBMINDIA', 'SBM Bank India'],
        // Co-operative banks
        ['SARASWAT', 'Saraswat Co-operative Bank'],
        ['COSMOS', 'Cosmos Co-operative Bank'],
        ['SVC', 'SVC Co-operative Bank'],
        ['TJSB', 'TJSB Sahakari Bank'],
        ['ABHYUDAYA', 'Abhyudaya Co-operative Bank'],
        ['BHARATCOOP', 'Bharat Co-operative Bank (Mumbai)'],
        ['KALUPUR', 'Kalupur Commercial Co-operative Bank'],
        ['STATECOOP', 'State Co-operative Bank'],
        ['DCCB', 'District Central Co-operative Bank'],
    ];

    /** Tables where a bank is picked, each with its typed name to carry over. */
    public const TABLES = ['cheques', 'fee_receipts', 'ledgers', 'staff', 'payroll_lines'];

    public function up(): void
    {
        LookupBackfill::seed('bank', self::BANKS);

        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'bank_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->foreignId('bank_id')->nullable()->after('bank_name')->constrained('lookups')->nullOnDelete();
                });
            }

            // A name typed before, not on the national list: the school's own
            // bank. Its code is made from the name, so the update SQL makes
            // the same one.
            DB::statement(<<<SQL
                INSERT IGNORE INTO lookups (school_id, type, code, name, sort_order, is_active, created_at, updated_at)
                SELECT DISTINCT x.school_id, 'bank', LEFT(CONCAT('X', UPPER(MD5(LOWER(TRIM(x.bank_name))))), 20), TRIM(x.bank_name), 5000, 1, NOW(), NOW()
                FROM {$table} x
                WHERE x.bank_id IS NULL AND TRIM(COALESCE(x.bank_name, '')) <> ''
                  AND NOT EXISTS (SELECT 1 FROM lookups n WHERE n.school_id = 0 AND n.type = 'bank' AND LOWER(n.name) = LOWER(TRIM(x.bank_name)))
                SQL);

            // Every typed name now points at its bank: the national one
            // first, else the school's own.
            DB::statement(<<<SQL
                UPDATE {$table} x
                JOIN lookups l ON l.type = 'bank' AND l.school_id IN (0, x.school_id) AND LOWER(l.name) = LOWER(TRIM(x.bank_name))
                SET x.bank_id = l.id
                WHERE x.bank_id IS NULL AND TRIM(COALESCE(x.bank_name, '')) <> '' AND l.deleted_at IS NULL
                SQL);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'bank_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropConstrainedForeignId('bank_id');
                });
            }
        }

        DB::table('lookups')->where('type', 'bank')->delete();
    }
};
