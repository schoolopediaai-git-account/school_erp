<?php

/*
| The no-AI chatbot (docs/design/chatbot-no-ai.md). Everything here is data
| the matcher reads - thresholds, the built-in vocabulary - so tuning it is a
| config change, not a code change. A school's own synonyms (kb_synonyms,
| Settings -> Bot training) sit on top of `synonyms` and win over it.
*/

return [

    /*
    | Scores run 0..1. At or above `high` the best match is answered (with
    | the next matches as related answers); between `low` and `high` the top
    | matches are offered as "Did you mean"; below `low` the question is
    | logged as unanswered for Bot training. `low` is set so that a question
    | sharing even one telling word with an answer gets a list rather than
    | "I do not know" (owner, 2026-10-22: search-engine style).
    */
    'thresholds' => [
        'high' => 0.6,
        'low' => 0.2,
    ],

    /* How many "did you mean" choices at most. */
    'suggestions' => 4,

    /*
    | Learning: a picked suggestion becomes an approved paraphrase once this
    | many DIFFERENT people have picked the same answer for the same question.
    */
    'auto_approve_users' => 3,

    /*
    | AI-assisted learning (App\Services\Chatbot\AiTrainer). When the rule
    | engine cannot answer, an AI (Claude or OpenRouter) is asked only which
    | known answer the question means - it never answers and never sees school
    | data. The provider, keys, models and daily limit are the super admin's
    | (chatbot_settings).
    |
    | min_confidence      below this, the AI's pick is ignored
    | negative_cache_days a question shape sent once is not sent again for this long
    | max_tokens          cap on the AI's reply (a small JSON object)
    */
    'ai' => [
        'min_confidence' => 0.7,
        'negative_cache_days' => 30,
        'max_tokens' => 1024,
    ],

    /*
    | Fuzzy matching: a word of at least `min_length` letters that is not in
    | the vocabulary is corrected to the nearest vocabulary word within
    | `max_distance` edits (Levenshtein). Shorter words are too easy to turn
    | into the wrong word ("kal" -> "kam").
    */
    'fuzzy' => [
        'min_length' => 5,
        'max_distance' => 2,
    ],

    /* Absentee and name lists are cut at this many names, with "and N more". */
    'max_names' => 30,

    /* The help docs the engine reads - docs/help/<name>.md, or '*' for all. */
    'help_docs' => ['*'],

    /*
    | Sections that are not answers of their own: their bullets are attached to
    | the other answers of the same file as "if something goes wrong" tips.
    */
    'tip_sections' => ['things that go wrong', 'when something does not work'],

    /*
    | Several words that mean one thing, joined before the text is split into
    | words. Longest first is not required: the list is applied longest first.
    */
    'phrases' => [
        'how many' => 'count',
        'how much' => 'amount',
        'kitne hain' => 'count',
        'roll number' => 'rollno',
        'roll no' => 'rollno',
        'rol nanbar' => 'rollno',
        'rol nambar' => 'rollno',
        'roll nambar' => 'rollno',
        'roll nanbar' => 'rollno',
        'admission number' => 'admissionno',
        'admission no' => 'admissionno',
        'adm no' => 'admissionno',
        'pravesh sankhya' => 'admissionno',
        'admission date' => 'admissiondate', 'admissino date' => 'admissiondate',
        'admision date' => 'admissiondate', 'addmission date' => 'admissiondate',
        'date of admission' => 'admissiondate', 'admitted on' => 'admissiondate',
        'admission ki date' => 'admissiondate', 'admission ki tarikh' => 'admissiondate',
        'pravesh tithi' => 'admissiondate', 'pravesh ki tarikh' => 'admissiondate',
        'dakhila tarikh' => 'admissiondate', 'dakhile ki tarikh' => 'admissiondate',
        'date of birth' => 'dob', 'birth date' => 'dob', 'birthdate' => 'dob',
        'janm tithi' => 'dob', 'janam tithi' => 'dob', 'janm din' => 'dob', 'janam din' => 'dob',
        'janm tarikh' => 'dob', 'janam tarikh' => 'dob', 'janm ki tarikh' => 'dob', 'janam ki tarikh' => 'dob',
        'blood group' => 'bloodgroup', 'blood grp' => 'bloodgroup', 'khoon ka group' => 'bloodgroup',
        'rakt samooh' => 'bloodgroup', 'rakt samuh' => 'bloodgroup',
        'aadhaar number' => 'aadhaar',
        'aadhar number' => 'aadhaar',
        'aadhaar card' => 'aadhaar',
        'aadhar card' => 'aadhaar',
        'adhar card' => 'aadhaar',
        'phone number' => 'phone',
        'mobile number' => 'phone',
        'contact number' => 'phone',
        'fon nanbar' => 'phone',
        'id card' => 'idcard',
        'id cards' => 'idcard',
        'identity card' => 'idcard',
        'pehchan patra' => 'idcard',
        'nahi aaya' => 'absent',
        'nahi aaye' => 'absent',
        'nahin aaya' => 'absent',
        'nahin aaye' => 'absent',
        'nahi aai' => 'absent',
        'nahi aayi' => 'absent',
        'nahin aayi' => 'absent',
        'not present' => 'absent',
        'did not come' => 'absent',
        'this month' => 'thismonth',
        'is mahine' => 'thismonth',
        'iss mahine' => 'thismonth',
        'is mahina' => 'thismonth',
        'last month' => 'lastmonth',
        'pichhle mahine' => 'lastmonth',
        'pichle mahine' => 'lastmonth',
        'pichhale mahine' => 'lastmonth',
        'pichhla mahina' => 'lastmonth',
        'day before yesterday' => 'parso',
        'ghar ka pata' => 'address',
        'kis tarah' => 'how',
        'below 75' => 'below 75',
        'excel sheet' => 'export',
    ],

    /*
    | Loose Hinglish spellings (language hi-Latn) => the one spelling every
    | other list here uses (owner, 2026-11-28). Applied to each word first, so
    | "keyse", "kese" and "kaise" are one word for the synonyms, the stop
    | words, the phrases ("nhi aaya" is "nahi aaya") and the language count.
    | Only words that are not English: "he", "h", "me" and "main" are already
    | stop words like "hai" and "mein", and are left as typed ("6 H" is a
    | section, "main gate" is English).
    */
    'spellings' => [
        // kaise (how)
        'keyse' => 'kaise', 'kese' => 'kaise', 'kesay' => 'kaise', 'kaisey' => 'kaise', 'kaisay' => 'kaise',
        'kayse' => 'kaise', 'kaese' => 'kaise', 'kesey' => 'kaise', 'keise' => 'kaise',
        // kitne / kitni / kitna (how many)
        'kitane' => 'kitne', 'ketne' => 'kitne', 'kitny' => 'kitne', 'kitnay' => 'kitne', 'kitney' => 'kitne',
        'kitine' => 'kitne', 'ketni' => 'kitni', 'kitani' => 'kitni', 'kitnee' => 'kitni', 'ketna' => 'kitna',
        'kitana' => 'kitna',
        // aaj / kal (today / yesterday)
        'aj' => 'aaj', 'kl' => 'kal', 'kall' => 'kal',
        // nahi (not). "nai" is also "new" (nayi): Normalizer reads it as nahi
        // only before a verb ("nai aaya"), see Normalizer::NAI_VERBS.
        'nhi' => 'nahi', 'nehi' => 'nahi', 'nahee' => 'nahi', 'nahii' => 'nahi', 'nhin' => 'nahi',
        'nahiin' => 'nahi', 'nhai' => 'nahi',
        // hai / hain (is / are)
        'haii' => 'hai', 'hae' => 'hai', 'hein' => 'hain', 'haen' => 'hain',
        // mein (in)
        'mei' => 'mein', 'mien' => 'mein',
        // absent
        'absant' => 'absent', 'apsent' => 'absent', 'absnt' => 'absent', 'abesent' => 'absent', 'absest' => 'absent',
        'absunt' => 'absent', 'absente' => 'absent',
        // bachche (children)
        'bacche' => 'bachche', 'bache' => 'bachche', 'bachhe' => 'bachche', 'bachey' => 'bachche',
        'bacchey' => 'bachche', 'bachchey' => 'bachche', 'bachon' => 'bachchon', 'bacchon' => 'bachchon',
        // girls / boys
        'ladkiya' => 'ladkiyan', 'larkiyan' => 'ladkiyan', 'larkiya' => 'ladkiyan', 'ladkiyaan' => 'ladkiyan',
        'larkiyaan' => 'ladkiyan', 'larkiyon' => 'ladkiyon', 'larki' => 'ladki', 'larke' => 'ladke',
        'ladkey' => 'ladke', 'larkey' => 'ladke', 'larka' => 'ladka', 'larkon' => 'ladkon',
        // aaya (came), for "nahi aaya"
        'aya' => 'aaya', 'ayi' => 'aayi',
        // other everyday words
        'koun' => 'kaun', 'kaon' => 'kaun', 'kyaa' => 'kya',
        'btao' => 'batao', 'bataao' => 'batao',
    ],

    /*
    | word => the one canonical word the matcher works with. Hindi words are
    | written as the transliterator spells them (Normalizer), so a Devanagari
    | question and a Roman Hinglish one land on the same word.
    */
    'synonyms' => [
        // attendance
        'attendance' => 'attendance', 'attendence' => 'attendance', 'atendance' => 'attendance',
        'attandance' => 'attendance', 'attendace' => 'attendance', 'hajiri' => 'attendance',
        'haziri' => 'attendance', 'hazri' => 'attendance', 'hajri' => 'attendance',
        'haajiri' => 'attendance', 'hajari' => 'attendance', 'upasthiti' => 'attendance',
        'upastithi' => 'attendance', 'presence' => 'attendance',
        // absent / present / late / leave
        'absent' => 'absent', 'absents' => 'absent', 'absentee' => 'absent', 'absentees' => 'absent',
        'gairhazir' => 'absent', 'gairhajir' => 'absent', 'gairhaajir' => 'absent',
        'anupasthit' => 'absent', 'gayab' => 'absent', 'absence' => 'absent', 'absences' => 'absent',
        'present' => 'present', 'hazir' => 'present', 'hajir' => 'present', 'haajir' => 'present',
        'upasthit' => 'present',
        'late' => 'late', 'der' => 'late', 'deri' => 'late',
        'leave' => 'leave',
        'holiday' => 'holiday', 'holidays' => 'holiday', 'chhutti' => 'holiday', 'chutti' => 'holiday',
        'chhuti' => 'holiday', 'avkash' => 'holiday', 'sunday' => 'holiday', 'ravivar' => 'holiday',
        // people
        'student' => 'student', 'students' => 'student', 'bachcha' => 'student', 'bachche' => 'student',
        'bachchon' => 'student', 'bacche' => 'student', 'bache' => 'student', 'baccha' => 'student',
        'bachha' => 'student', 'bachhe' => 'student', 'chhatra' => 'student', 'chatra' => 'student',
        'chhatron' => 'student', 'vidyarthi' => 'student', 'vidyarthiyon' => 'student', 'pupil' => 'student',
        'pupils' => 'student', 'kid' => 'student', 'kids' => 'student', 'child' => 'student',
        'children' => 'student', 'ladka' => 'student', 'ladki' => 'student', 'ladke' => 'student',
        'father' => 'father', 'papa' => 'father', 'pita' => 'father', 'pitaji' => 'father', 'dad' => 'father',
        'daddy' => 'father', 'abba' => 'father', 'fathers' => 'father',
        'mother' => 'mother', 'mummy' => 'mother', 'mumma' => 'mother', 'mata' => 'mother', 'maa' => 'mother',
        'mom' => 'mother', 'ammi' => 'mother', 'mothers' => 'mother',
        'guardian' => 'guardian', 'guardians' => 'guardian', 'abhibhavak' => 'guardian', 'parent' => 'guardian',
        'parents' => 'guardian',
        'sibling' => 'sibling', 'siblings' => 'sibling', 'bhai' => 'sibling', 'behan' => 'sibling',
        'bahan' => 'sibling', 'brother' => 'sibling', 'sister' => 'sibling',
        'teacher' => 'teacher', 'shikshak' => 'teacher', 'adhyapak' => 'teacher',
        'staff' => 'staff', 'karmachari' => 'staff',
        // school structure
        'class' => 'class', 'classes' => 'class', 'kaksha' => 'class', 'kaksh' => 'class', 'klas' => 'class',
        'std' => 'class', 'standard' => 'class', 'darja' => 'class',
        'section' => 'section', 'sections' => 'section', 'sec' => 'section', 'sekshan' => 'section',
        'varg' => 'section',
        // record fields
        'rollno' => 'rollno', 'roll' => 'rollno',
        'admissionno' => 'admissionno',
        'aadhaar' => 'aadhaar', 'aadhar' => 'aadhaar', 'adhar' => 'aadhaar', 'adhaar' => 'aadhaar',
        'phone' => 'phone', 'mobile' => 'phone', 'contact' => 'phone', 'fon' => 'phone', 'mob' => 'phone',
        'phon' => 'phone',
        'address' => 'address', 'pata' => 'address',
        'admissiondate' => 'admissiondate',
        'dob' => 'dob', 'birthday' => 'dob', 'janmdin' => 'dob', 'janamdin' => 'dob', 'bday' => 'dob',
        'bloodgroup' => 'bloodgroup',
        'gender' => 'gender', 'ling' => 'gender', 'sex' => 'gender',
        'category' => 'category', 'caste' => 'category', 'jati' => 'category',
        'religion' => 'religion', 'dharm' => 'religion', 'dharma' => 'religion', 'dharam' => 'religion',
        'house' => 'house',
        'naam' => 'name', 'nam' => 'name', 'name' => 'name',
        // actions
        'add' => 'add', 'jodna' => 'add', 'jodo' => 'add', 'jod' => 'add', 'joden' => 'add', 'jodein' => 'add',
        'naya' => 'add', 'nayi' => 'add', 'naye' => 'add', 'nai' => 'add', 'new' => 'add', 'admit' => 'add',
        // Its own word, not 'add': "naya admission" was only "add" and found "Add a new session".
        'admission' => 'admission', 'admissions' => 'admission', 'dakhila' => 'admission', 'daakhila' => 'admission',
        'bharti' => 'admission', 'pravesh' => 'admission',
        'payment' => 'payment', 'payments' => 'payment', 'jama' => 'payment', 'jamaa' => 'payment',
        'collect' => 'payment', 'deposit' => 'payment',
        'edit' => 'edit', 'badlo' => 'edit', 'badalna' => 'edit', 'badle' => 'edit', 'change' => 'edit',
        'sudhar' => 'edit', 'sudharna' => 'edit', 'update' => 'edit', 'modify' => 'edit', 'correct' => 'edit',
        'remove' => 'remove', 'delete' => 'remove', 'hatao' => 'remove', 'hatana' => 'remove',
        'hataen' => 'remove', 'mitao' => 'remove',
        'export' => 'export', 'excel' => 'export', 'download' => 'export', 'nikalo' => 'export',
        'nikalna' => 'export', 'nikalen' => 'export', 'spreadsheet' => 'export', 'csv' => 'export',
        'photo' => 'photograph', 'photos' => 'photograph', 'photograph' => 'photograph',
        'photographs' => 'photograph', 'tasveer' => 'photograph', 'tasvir' => 'photograph', 'foto' => 'photograph',
        'pic' => 'photograph', 'picture' => 'photograph', 'faoto' => 'photograph',
        'mark' => 'mark', 'lagana' => 'mark', 'lagaye' => 'mark', 'lagayen' => 'mark', 'lagaen' => 'mark',
        'lagao' => 'mark', 'lagani' => 'mark', 'lagate' => 'mark', 'lagti' => 'mark', 'bharna' => 'mark',
        // Hinglish "bharein" is typing figures in: "marks kaise bharein" is entering marks.
        'enter' => 'enter', 'bharein' => 'enter', 'bharen' => 'enter', 'bharo' => 'enter', 'bhariye' => 'enter',
        'find' => 'find', 'search' => 'find', 'dhundo' => 'find', 'dhoondo' => 'find', 'khojo' => 'find',
        'khoje' => 'find', 'dhundhna' => 'find', 'dhundhe' => 'find',
        'renumber' => 'renumber',
        // question words the intents read (removed before help articles are scored)
        'kaun' => 'who', 'kon' => 'who', 'who' => 'who', 'kaunse' => 'who', 'kaun-kaun' => 'who',
        'count' => 'count', 'kitne' => 'count', 'kitna' => 'count', 'kitni' => 'count', 'total' => 'count',
        'sankhya' => 'count', 'strength' => 'count',
        'where' => 'where', 'kahan' => 'where', 'kaha' => 'where', 'kahaan' => 'where', 'kidhar' => 'where',
        'kidar' => 'where',
        'how' => 'how', 'kaise' => 'how', 'kese' => 'how', 'kaisey' => 'how', 'tarika' => 'how',
        'tareeka' => 'how', 'process' => 'how', 'steps' => 'how',
        'all' => 'all', 'sab' => 'all', 'sabke' => 'all', 'sabka' => 'all', 'sabki' => 'all', 'sabhi' => 'all',
        'saare' => 'all', 'sare' => 'all', 'every' => 'all', 'everyone' => 'all', 'everybody' => 'all',
        // time
        'today' => 'today', 'aaj' => 'today', 'aj' => 'today', 'todays' => 'today',
        'yesterday' => 'yesterday', 'kal' => 'yesterday', 'kl' => 'yesterday',
        'parso' => 'parso',
        'month' => 'month', 'months' => 'month', 'mahina' => 'month', 'mahine' => 'month', 'maheena' => 'month',
        'monthly' => 'month',
        'year' => 'year', 'saal' => 'year', 'sal' => 'year', 'varsh' => 'year', 'yearly' => 'year',
        'varshik' => 'year',
        // reports
        'report' => 'report', 'reports' => 'report', 'riport' => 'report', 'register' => 'report',
        'rajistar' => 'report', 'rajister' => 'report',
        'list' => 'list', 'lists' => 'list', 'suchi' => 'list', 'soochi' => 'list',
        'below' => 'below', 'kam' => 'below', 'under' => 'below', 'less' => 'below', 'neeche' => 'below',
        'low' => 'below', 'defaulter' => 'below', 'defaulters' => 'below',
        'percent' => 'percent', 'percentage' => 'percent', 'pratishat' => 'percent',
        'summary' => 'summary', 'compare' => 'summary',
    ],

    /*
    | Words that carry no meaning for matching, English and Hindi / Hinglish.
    | Applied after synonyms, so a word listed in both is a synonym.
    */
    'stop_words' => [
        // English
        'a', 'an', 'the', 'is', 'are', 'am', 'was', 'were', 'be', 'been', 'to', 'of', 'in', 'on', 'for',
        'at', 'by', 'with', 'and', 'or', 'do', 'does', 'did', 'i', 'me', 'my', 'we', 'our', 'you', 'your',
        'it', 'its', 'this', 'that', 'these', 'those', 'can', 'could', 'should', 'would', 'will', 'please',
        'pls', 'plz', 'what', 'which', 'hey', 'hi', 'hello', 'tell', 'show', 'give', 'get', 'about', 'from',
        'there', 'here', 'have', 'has', 'had', 'any', 'some', 'want', 'need', 'see', 'know', 'open', 'go',
        'number', 'no', 'not', 'many', 'much', 'whose', 'whom', 'who\'s', 'one', 'as', 'so', 'into', 'up',
        'them', 'their', 'they', 'he', 'she', 'his', 'her', 'him', 'us', 'list?', 'details', 'detail', 'info',
        // Hindi / Hinglish
        'ka', 'ki', 'ke', 'ko', 'se', 'me', 'mein', 'men', 'mai', 'main', 'mujhe', 'hai', 'hain', 'h', 'tha',
        'thi', 'the', 'ho', 'hota', 'hoti', 'hote', 'kya', 'kab', 'kyon', 'kyu', 'kyun', 'ye', 'yeh', 'wo',
        'woh', 'vo', 'iss', 'us', 'uss', 'aur', 'ya', 'bhi', 'to', 'toh', 'na', 'nahi', 'nahin', 'ji', 'hum',
        'mera', 'meri', 'mere', 'apna', 'apne', 'apni', 'kar', 'karo', 'karen', 'karein', 'karna', 'kare',
        'kariye', 'karte', 'karta', 'batao', 'bataiye', 'bata', 'batana', 'dikhao', 'dikhaiye', 'dikha',
        'dikhana', 'chahiye', 'de', 'dena', 'dijiye', 'zara', 'jara', 'wala', 'wale', 'wali', 'waala',
        'liye', 'lie', 'raha', 'rahe', 'rahi', 'gaya', 'gaye', 'gayi', 'par', 'pe', 'tak', 'abhi', 'kripya',
        'kholo', 'kholiye', 'aaya', 'aaye', 'aayi', 'hua', 'hue', 'hui', 'sakte', 'sakta', 'sakti', 'ek',
        'kuch', 'koi', 'kis', 'kisi', 'kaunsa', 'kaunsi', 'konsa', 'konsi', 'bare', 'baare', 'jankari',
        'jaankari', 'sir', 'madam', 'maam', 'ab', 'phir', 'fir', 'unka', 'unki', 'uska', 'uski', 'iska',
        'iski', 'inka', 'inki', 'aap', 'aapka', 'aapki', 'tum', 'hamara', 'hamari', 'le', 'lo', 'lena',
        'dekhen', 'dekhe', 'dekhna', 'dekho', 'hisab', 'hisaab', 'anusar',
        'lijiye', 'jaye', 'jaaye', 'jaata', 'jata', 'jati', 'jaati', 'hoga', 'hogi', 'honge', 'diya', 'diye',
    ],

    /*
    | Devanagari words spelt the way Hinglish writes them - checked before the
    | letter-by-letter transliteration, which cannot know that आज is "aaj".
    */
    'hindi_words' => [
        'आज' => 'aaj', 'कल' => 'kal', 'परसों' => 'parso', 'कितने' => 'kitne', 'कितना' => 'kitna',
        'कितनी' => 'kitni', 'हाजिरी' => 'hajiri', 'हाज़िरी' => 'hajiri', 'हाजरी' => 'hajiri',
        'उपस्थिति' => 'upasthiti', 'अनुपस्थित' => 'anupasthit', 'उपस्थित' => 'upasthit',
        'गैरहाजिर' => 'gairhazir', 'गैरहाज़िर' => 'gairhazir', 'छात्र' => 'chhatra', 'छात्रों' => 'chhatron',
        'बच्चा' => 'bachcha', 'बच्चे' => 'bachche', 'बच्चों' => 'bachchon', 'विद्यार्थी' => 'vidyarthi',
        'कक्षा' => 'kaksha', 'क्लास' => 'class', 'सेक्शन' => 'section', 'महीना' => 'mahina', 'महीने' => 'mahine',
        'इस' => 'is', 'पिछले' => 'pichhle', 'साल' => 'saal', 'रोल' => 'roll', 'नंबर' => 'number',
        'नम्बर' => 'number', 'फोन' => 'phone', 'फ़ोन' => 'phone', 'मोबाइल' => 'mobile', 'पता' => 'pata',
        'आधार' => 'aadhaar', 'नाम' => 'naam', 'पिता' => 'pita', 'पापा' => 'papa', 'माता' => 'mata',
        'मम्मी' => 'mummy', 'रिपोर्ट' => 'report', 'सूची' => 'suchi', 'कौन' => 'kaun', 'कहाँ' => 'kahan',
        'कहां' => 'kahan', 'कैसे' => 'kaise', 'जोड़ें' => 'joden', 'जोड़े' => 'joden', 'जोड़ना' => 'jodna',
        'नया' => 'naya', 'नई' => 'nayi', 'लगाएं' => 'lagayen', 'लगाएँ' => 'lagayen', 'लगाये' => 'lagaye',
        'लगाना' => 'lagana', 'छुट्टी' => 'chhutti', 'प्रतिशत' => 'pratishat', 'कम' => 'kam',
        'है' => 'hai', 'हैं' => 'hain', 'में' => 'mein', 'की' => 'ki', 'का' => 'ka', 'के' => 'ke',
        'जनवरी' => 'january', 'फरवरी' => 'february', 'फ़रवरी' => 'february', 'मार्च' => 'march',
        'अप्रैल' => 'april', 'मई' => 'may', 'जून' => 'june', 'जुलाई' => 'july', 'अगस्त' => 'august',
        'सितंबर' => 'september', 'सितम्बर' => 'september', 'अक्टूबर' => 'october', 'अक्तूबर' => 'october',
        'नवंबर' => 'november', 'नवम्बर' => 'november', 'दिसंबर' => 'december', 'दिसम्बर' => 'december',
        'एक' => 'ek', 'दो' => 'do', 'तीन' => 'teen', 'चार' => 'char', 'पांच' => 'paanch', 'पाँच' => 'paanch',
        'छह' => 'chhah', 'छः' => 'chhah', 'सात' => 'saat', 'आठ' => 'aath', 'नौ' => 'nau', 'दस' => 'das',
        'ग्यारह' => 'gyarah', 'बारह' => 'barah',
        'एक्सेल' => 'excel', 'निकालें' => 'nikalo', 'निकालना' => 'nikalna', 'निकालो' => 'nikalo',
        'स्प्रेडशीट' => 'spreadsheet', 'डाउनलोड' => 'download', 'देखें' => 'dekhen', 'देखना' => 'dekhna',
        'हिसाब' => 'hisab', 'फोटो' => 'photo', 'ढूंढें' => 'dhundhe', 'ढूँढें' => 'dhundhe', 'बदलना' => 'badalna',
        'हटाना' => 'hatana', 'रिपोर्ट्स' => 'report', 'सालाना' => 'yearly',
    ],

    /* Month words, English and Hinglish, to a month number. */
    'months' => [
        'january' => 1, 'jan' => 1, 'janvari' => 1, 'janavari' => 1,
        'february' => 2, 'feb' => 2, 'farvari' => 2, 'pharavari' => 2,
        'march' => 3, 'mar' => 3, 'maarch' => 3,
        'april' => 4, 'apr' => 4, 'aprail' => 4, 'aprel' => 4,
        'may' => 5,
        'june' => 6, 'jun' => 6, 'joon' => 6,
        'july' => 7, 'jul' => 7, 'julai' => 7, 'jullai' => 7,
        'august' => 8, 'aug' => 8, 'agast' => 8, 'agust' => 8,
        'september' => 9, 'sep' => 9, 'sept' => 9, 'sitambar' => 9, 'sitanbar' => 9,
        'october' => 10, 'oct' => 10, 'aktubar' => 10, 'aktoobar' => 10,
        'november' => 11, 'nov' => 11, 'navambar' => 11, 'navanbar' => 11,
        'december' => 12, 'dec' => 12, 'disambar' => 12, 'disanbar' => 12,
    ],

    /*
    | Number words that may name a class - only read as one right after
    | "class" / "kaksha", since "do" is also "give".
    */
    'number_words' => [
        'ek' => 1, 'one' => 1, 'do' => 2, 'two' => 2, 'teen' => 3, 'three' => 3, 'char' => 4, 'four' => 4,
        'paanch' => 5, 'panch' => 5, 'five' => 5, 'chhah' => 6, 'chhe' => 6, 'six' => 6, 'saat' => 7,
        'seven' => 7, 'aath' => 8, 'eight' => 8, 'nau' => 9, 'nine' => 9, 'das' => 10, 'ten' => 10,
        'gyarah' => 11, 'eleven' => 11, 'barah' => 12, 'twelve' => 12,
    ],
];
