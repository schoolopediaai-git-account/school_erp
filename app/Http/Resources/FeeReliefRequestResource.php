<?php

namespace App\Http\Resources;

use App\Models\FeeDemand;
use App\Models\FeeReliefRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One waive off / concession request above the counter limit, as the app's
 * Approvals screen reads it (docs/design/director-app-contract.md 3).
 *
 * `kind` is the contract's two words: a request with a concession and no
 * waive off is `concession`; everything else - a waive off, a late fee waive
 * off, or a waive off with a concession beside it - is `waive`. `lines` says
 * what exactly is asked for, a line per part, so nothing is hidden by that.
 *
 * Expects student.currentEnrollment.schoolClass/section, requester.role and
 * decider loaded.
 *
 * @mixin FeeReliefRequest
 */
class FeeReliefRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var FeeReliefRequest $relief */
        $relief = $this->resource;
        $student = $relief->student;
        $enrolment = $student?->currentEnrollment;
        $waive = round((float) $relief->waive_amount, 2);
        $concession = round((float) $relief->concession_amount, 2);
        $concessionOnly = $relief->kind !== FeeReliefRequest::FINE && $waive <= 0.004 && $concession > 0.004;

        return [
            'id' => $relief->id,
            'kind' => $concessionOnly ? 'concession' : 'waive',
            'kind_label' => match (true) {
                $relief->kind === FeeReliefRequest::FINE => __('Late fee waive off'),
                $concessionOnly => __('Concession'),
                $concession > 0.004 => __('Waive off and concession'),
                default => __('Waive off'),
            },
            'student' => $student === null ? null : [
                'id' => $student->id,
                'name' => $student->fullName(),
                'admission_no' => $student->admission_no,
                'class_section' => $enrolment ? trim(($enrolment->schoolClass?->name ?? '').' '.($enrolment->section?->name ?? '')) : null,
                'rte' => $student->isRte(),
            ],
            'lines' => $this->lines($relief, $waive, $concession),
            'amount' => $relief->total(),
            'reason' => collect([$relief->waive_reason, $relief->concession_reason])->filter()->unique()->implode(' · ') ?: null,
            'asked_by' => $this->person($relief->requester?->name, $relief->requester?->role?->name),
            'asked_at' => $relief->created_at?->toIso8601String(),
            'status' => $relief->status,
            'status_label' => match ($relief->status) {
                FeeReliefRequest::PENDING => __('Waiting'),
                FeeReliefRequest::APPROVED => __('Approved'),
                default => __('Refused'),
            },
            'decided_by' => $relief->decider?->name,
            'decided_at' => $relief->decided_at?->toIso8601String(),
            'note' => $relief->decision_note,
        ];
    }

    /** @return list<array{label: string, amount: float}> */
    private function lines(FeeReliefRequest $relief, float $waive, float $concession): array
    {
        if ($relief->kind === FeeReliefRequest::FINE) {
            $demand = FeeDemand::query()->with('head')->find((int) ($relief->demand_ids[0] ?? 0));
            $of = $demand ? trim(($demand->head?->name ? $demand->head->name.' ' : '').$demand->instalmentLabel()) : null;

            return [[
                'label' => $of ? __('Late fee - :of', ['of' => $of]) : __('Late fee'),
                'amount' => $waive,
            ]];
        }

        return array_values(array_filter([
            $waive > 0.004 ? ['label' => __('Waive off'), 'amount' => $waive] : null,
            $concession > 0.004 ? ['label' => __('Concession'), 'amount' => $concession] : null,
        ]));
    }

    /** "Rita (Accountant)" */
    private function person(?string $name, ?string $role): ?string
    {
        if ($name === null) {
            return null;
        }

        return $role ? $name.' ('.$role.')' : $name;
    }
}
