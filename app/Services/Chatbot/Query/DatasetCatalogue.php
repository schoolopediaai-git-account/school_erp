<?php

namespace App\Services\Chatbot\Query;

use App\Models\User;
use App\Services\Chatbot\Access;
use Insidedigit\ErpLicence\License;

/**
 * The datasets one person may query - wall 1 of chatbot-rag-plan.md §5.
 *
 * Staff only for now (contract: parents come later, with ParentScope). A
 * dataset is on the menu when the person holds any one of its abilities
 * (Access::allowsAny, the same answer every screen gives) and its licence
 * module is on. A dataset the person may not use is not mentioned at all.
 */
final class DatasetCatalogue
{
    /** @var list<Dataset>|null */
    private ?array $all = null;

    public function __construct(private readonly Access $access) {}

    /**
     * @return array<string, Dataset> name => dataset, only those this staff
     *                                person may use (abilities + licence); [] for a parent
     */
    public function menu(User $user, bool $isParent): array
    {
        if ($isParent || $this->access->isParent($user)) {
            return [];
        }

        $disabled = app(License::class)->current()->disabledModules();
        $menu = [];

        foreach ($this->all() as $dataset) {
            if ($dataset->module() !== null && in_array($dataset->module(), $disabled, true)) {
                continue;
            }

            if ($this->access->allowsAny($user, $dataset->abilities())) {
                $menu[$dataset->name()] = $dataset;
            }
        }

        return $menu;
    }

    /**
     * Plain text for the system prompt: each dataset, its columns and their
     * meanings. The same text for the same menu (prompt cache): no dates,
     * no names, no counts.
     *
     * @param  array<string, Dataset>  $menu
     */
    public function describe(array $menu): string
    {
        if ($menu === []) {
            return '(no datasets)';
        }

        $blocks = [];

        foreach ($menu as $name => $dataset) {
            $lines = [$name.': '.$dataset->description()];

            foreach ($dataset->columns() as $column => $about) {
                $lines[] = '  - '.$column.' ('.$about['type'].'): '.$about['meaning'];
            }

            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks);
    }

    /**
     * Every dataset in config/chatbot-datasets.php, in its order.
     *
     * @return list<Dataset>
     */
    public function all(): array
    {
        return $this->all ??= array_values(array_map(
            fn (string $class) => app($class),
            (array) config('chatbot-datasets.datasets', []),
        ));
    }
}
