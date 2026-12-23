# Chatbot RAG + safe queries — tasks

> Plan: `chatbot-rag-plan.md`. Contract: `chatbot-rag-contract.md`. Started 2026-11-28. Tick `[x]` when done.

## P1 Query engine
- [x] P1.1 `phpmyadmin/sql-parser` added; `chatbot_readonly` connection; `.env.example` keys
- [x] P1.2 `Dataset`, `DatasetCatalogue` (abilities + licence, staff only)
- [x] P1.3 Datasets `ds_students`, `ds_attendance`, `ds_fee_dues`, `ds_classes`
- [x] P1.4 `SqlChecker` + `CheckResult`
- [x] P1.5 `QueryParams`, `QueryRunner`, `QueryResult` (CTEs, read-only, 5 s)
- [x] P1.6 `ChatbotQueryWallTest` green
- [x] P1.7 `ChatbotQueryScopeTest` green

## P2 Claude side
- [x] P2.1 `ChatReply::$table`, language codes
- [x] P2.2 `query_data` tool + menu in system prompt + multilingual prompt
- [x] P2.3 Rows never go to Claude (fixed tools, DataTopics, find_student)
- [x] P2.4 `QueryReply` (summary fill, table)
- [x] P2.5 `AiAnswerer::answer()` returns `query`
- [x] P2.6 `PhraseMaker`
- [x] P2.7 `ChatbotQueryPrivacyTest` + existing AI tests green

## P3 Saved queries + languages
- [x] P3.1 Migrations + models + ChatbotSetting fields
- [x] P3.2 `Normalizer::language`, Devanagari digits / Hindi months / कक्षा in `SlotParser`, name transliteration
- [x] P3.3 `SavedQueries::keep` / `vote` (sql_hash dedupe, pending → approved)
- [x] P3.4 `PhrasingChecker` (slots, opposite words, clashes)
- [x] P3.5 `SavedQueries::match` / `replay` / `suggestions`
- [x] P3.6 `ChatbotService` order for English and non-English; `Phrases` per language
- [x] P3.7 `ChatbotSavedQueryTest`, `ChatbotPhrasingsTest`, `ChatbotLanguagesTest` + existing related tests green

## P4 Screens + API
- [x] P4.1 Bot training: Saved queries tab (list, drawer, phrasings, clashes, Run as me)
- [x] P4.2 Bot training: Languages, Bot phrases (Make phrases), `answers_with_queries` switch
- [x] P4.3 Chat window table reply (50 / Show all, RTE badge)
- [x] P4.4 Usage report columns
- [x] P4.5 API table reply + `docs/api.md` + copy to mobile repo
- [x] P4.6 `chatbot-rag-update.sql` for live
- [x] P4.7 Help article + screen tests green

## F1 Follow-ups core (plan §9)
- [x] F1.1 Migration + model `ChatbotQueryFollowup`
- [x] F1.2 `Conversation` keeps last query (id or pending SQL, slots, english, row count, single student)
- [x] F1.3 Follow-up detection (no subject / joiners, en + hi-Latn + hi)
- [x] F1.4 Slot-only reuse without Claude; learnt follow-up match
- [x] F1.5 Claude follow-up: last English question + SQL + slots, never rows; whole-question `english` saved
- [x] F1.6 Follow-up links kept on 👍; one-student table → "his attendance"
- [x] F1.7 `ChatbotFollowUpTest` + related existing tests green

## F2 Follow-ups screens + live SQL
- [x] F2.1 Saved query drawer: follow-ups list with remove
- [x] F2.2 `chatbot-rag-update.sql` gets `chatbot_query_followups`
- [x] F2.3 Help article line + screen test green

## G Chatbot additions (plan §17)
- [x] G1 `ds_lwtc_dues` dataset (`students.lwtc`)
- [x] G2 Hindi section letters अ/ब/स/द after a class
- [x] G3 Loose Hinglish spellings (synonyms, hi-Latn)
- [x] G4 Small talk replies (en, hi-Latn, hi), no Claude
- [x] G5 Tests green
