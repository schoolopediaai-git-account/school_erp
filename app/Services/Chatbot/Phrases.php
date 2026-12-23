<?php

namespace App\Services\Chatbot;

use App\Services\Chatbot\Saved\PhraseCopies;

/**
 * Every sentence the chatbot says.
 *
 * Answers are templates filled from the database - never generated - so the
 * whole of what the bot can say is this list plus the help docs. Kept in one
 * place so a sentence that reads wrong is corrected once.
 *
 * Languages (owner, 2026-11-28): the rule engine speaks English only, so
 * its own replies pass 'en'. A school may keep a copy of any sentence in
 * another language (chatbot_phrases_i18n, written on Bot training with "Make
 * phrases"); get() with that language reads the copy first and falls back
 * to the English. The English list here is the only source of keys.
 */
final class Phrases
{
    public const ENGLISH = 'en';

    private const EN = [
        'not_staff' => 'The assistant is not switched on for your role. Please ask the admin if you need it.',
        'denied' => 'This is not part of your role. Please ask the admin if you need it.',
        'unanswered' => 'I do not know that yet. I have noted the question so the admin can teach me.',
        'unanswered_learning' => 'I do not know that yet - I am learning it now. Ask me again in a minute.',
        'english_only' => 'Please ask your question in English. For example: “Who is absent today?” or “How do I add a new student?”',
        'suggested' => 'I am not sure what you mean. Did you mean one of these?',
        'help_intro' => ':title — :count steps.',
        'help_intro_one' => ':title — 1 step.',
        'help_text' => ':title',
        'tips_heading' => 'If something goes wrong:',
        'step_by_other' => '(Done by someone with the “:permission” permission) ',
        'step_by_role' => '(Done by :roles) ',
        'parent_only' => 'I can answer about your own children only.',
        'open_screen' => 'Open :screen',
        'where_is' => ':label is under :path.',
        'not_in_classes' => 'You can see only these classes: :classes.',
        'no_classes' => 'No class is given to you this session, so there is nobody I can show you.',
        'unknown_class' => 'I could not find that class.',
        'closed_day' => 'No attendance on :date — :reason.',
        'future_day' => ':date has not come yet.',
        'not_marked' => 'Attendance for :section on :date has not been marked yet.',
        'not_marked_any' => 'No attendance has been marked on :date yet.',
        'pending_sections' => 'Not marked yet: :sections.',
        'no_absent' => 'Nobody was absent in :section on :date.',
        'no_absent_any' => 'Nobody was absent on :date in the classes marked so far.',
        'absent_list' => 'Absent in :section on :date (:count of :total):',
        'absent_list_any' => 'Absent on :date (:count):',
        'more' => '…and :count more.',
        'on_leave' => 'On leave: :names.',
        'section_day' => ':section on :date: present :present, absent :absent, late :late, leave :leave, half day :half — :percent% (:marked of :total marked).',
        'student_month' => ':student — :month: attended :attended of :marked days marked (:percent%). Absent :absent, late :late, leave :leave, half day :half.',
        'student_month_none' => 'No attendance has been marked for :student in :month.',
        'student_not_found' => 'I could not find a student called “:name” among the students you can see.',
        'which_student' => 'More than one student matches “:name”. Which one?',
        'which_student_none' => 'Whose details do you want? Please type the student’s name.',
        'count_section' => ':section has :count students on the roll.',
        'count_all' => 'There are :count students on the roll in :scope.',
        'count_section_gender' => ':section has :count :gender students on the roll.',
        'count_all_gender' => 'There are :count :gender students on the roll in :scope.',
        'count_scope_all' => 'the school',
        'count_scope_mine' => 'your classes',
        'bulk_refused' => 'I give one student’s details at a time. For a list, use Export to Excel on the Students screen.',
        'info_line' => ':student (:class, roll :roll)',
        'field_roll' => 'Roll number: :value',
        'field_admission' => 'Admission number: :value',
        'field_admission_date' => 'Admitted on: :value',
        'field_dob' => 'Date of birth: :value',
        'field_gender' => 'Gender: :value',
        'field_blood_group' => 'Blood group: :value',
        'field_category' => 'Category: :value',
        'field_religion' => 'Religion: :value',
        'field_house' => 'House: :value',
        'field_class' => 'Class: :value',
        'field_father' => 'Father: :value',
        'field_mother' => 'Mother: :value',
        'field_guardian' => 'Parents: :value',
        'field_phone' => ':who’s mobile: :value',
        'field_address' => 'Address: :value',
        'field_aadhaar' => 'Aadhaar: :value',
        'field_aadhaar_masked' => 'Aadhaar: :value (the full number is not in your role)',
        'field_contact_denied' => 'Phone numbers and addresses are not in your role.',
        'field_missing' => 'Not recorded',
        'report_month' => 'Attendance · students — month report for :section, :month.',
        'report_month_pick' => 'Attendance · students — month report for :month. Choose the class and section on the report.',
        'report_year' => 'Attendance · students — year summary:scope.',
        'report_defaulters' => 'Attendance · students — students below :below%:scope.',
        'report_summary' => 'Attendance · students — class summary:scope.',
        'open_report' => 'Open the report',
        'open_attendance' => 'Open attendance',
        'open_students' => 'Open students',
        'section_pick' => ':class has more than one section. Which one?',
        'query_needs_detail' => 'Please type the whole question, with the class, section or date it is about.',
        'which_table_student' => 'The last answer has more than one student. Which one do you mean?',
        // Small talk (chatbot-rag-plan.md §17.4): SmallTalk.
        'smalltalk_greeting' => 'Hello! I am the school assistant.',
        'smalltalk_how_are_you' => 'I am fine, thank you for asking!',
        'smalltalk_thanks' => 'You are welcome!',
        'smalltalk_help' => 'Ask me about students, attendance, fees or how to do something in the ERP. For example: “Who is absent today?”',
        'smalltalk_help_parent' => 'Ask me about your child’s attendance, fees, homework or notices. For example: “Was my child present today?”',
    ];

    /**
     * The bot's own copies of a few sentences in Hinglish and Hindi, used
     * when the school has not kept its own (chatbot_phrases_i18n wins). Only
     * the small-talk lines: they must come back in the language they were
     * said in even before anyone presses "Make phrases".
     */
    private const COPIES = [
        'hi-Latn' => [
            'smalltalk_greeting' => 'Namaste! Main school ka assistant hoon.',
            'smalltalk_how_are_you' => 'Main theek hoon, poochhne ke liye dhanyavad!',
            'smalltalk_thanks' => 'Aapka swagat hai!',
            'smalltalk_help' => 'Mujhse students, attendance, fees ya ERP mein koi kaam kaise karein, yeh sab poochhiye. Jaise: “Who is absent today?”',
            'smalltalk_help_parent' => 'Mujhse apne bachche ki attendance, fees, homework ya notice ke baare mein poochhiye. Jaise: “Was my child present today?”',
        ],
        'hi' => [
            'smalltalk_greeting' => 'नमस्ते! मैं स्कूल का सहायक हूँ।',
            'smalltalk_how_are_you' => 'मैं ठीक हूँ, पूछने के लिए धन्यवाद!',
            'smalltalk_thanks' => 'आपका स्वागत है!',
            'smalltalk_help' => 'मुझसे विद्यार्थी, हाज़िरी, फ़ीस या ERP में कोई काम कैसे करें, यह सब पूछिए। जैसे: “Who is absent today?”',
            'smalltalk_help_parent' => 'मुझसे अपने बच्चे की हाज़िरी, फ़ीस, होमवर्क या सूचना के बारे में पूछिए। जैसे: “Was my child present today?”',
        ],
    ];

    /**
     * Every phrase key and its English text - for Bot training's "Bot
     * phrases" list and for PhraseMaker.
     *
     * @return array<string, string>
     */
    public static function english(): array
    {
        return self::EN;
    }

    /** @param  array<string, string|int|float>  $values */
    public static function get(string $key, string $language = self::ENGLISH, array $values = []): string
    {
        $template = null;

        if ($language !== self::ENGLISH && isset(self::EN[$key])) {
            $template = app(PhraseCopies::class)->get($key, $language) ?? self::builtInCopy($key, $language);
        }

        $template ??= self::EN[$key] ?? $key;

        // Longest placeholder first, so :section never eats :sections.
        uksort($values, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));

        foreach ($values as $name => $value) {
            $template = str_replace(':'.$name, (string) $value, $template);
        }

        return $template;
    }

    /** The bot's own copy of a sentence in a language (COPIES), or null. */
    public static function builtInCopy(string $key, string $language): ?string
    {
        return self::COPIES[$language][$key] ?? null;
    }

    /** Whether the school has its own copy of this sentence in the language. */
    public static function hasCopy(string $key, string $language): bool
    {
        return $language !== self::ENGLISH && isset(self::EN[$key]) && app(PhraseCopies::class)->get($key, $language) !== null;
    }

    /** "August 2026", as the screens show it. */
    public static function month(int $year, int $month, string $language = self::ENGLISH): string
    {
        $en = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

        return $en[$month].' '.$year;
    }
}
