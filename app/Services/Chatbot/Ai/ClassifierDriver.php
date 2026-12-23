<?php

namespace App\Services\Chatbot\Ai;

/**
 * One AI provider the chatbot can ask to classify a question (AiTrainer).
 * A driver sends one request and reports what came back; it never throws
 * for an API or network problem - that is a DriverResult with `error` set,
 * so a provider failing can never break the chat.
 *
 * Which driver runs is the super admin's choice (chatbot_settings.provider),
 * resolved through the `ai_provider` list's behaviour code - see
 * ClassifierDrivers. Tests bind fakes in the container; no test ever reaches
 * a real provider.
 */
interface ClassifierDriver
{
    public function classify(DriverRequest $request): DriverResult;
}
