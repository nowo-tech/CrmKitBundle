<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Controller;

use DateTimeImmutable;
use Nowo\CrmKitBundle\Domain\Enum\CategorySource;
use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\Service\ForecastReaderInterface;
use Nowo\UiKitBundle\View\Action;

/**
 * The *Forecast* row of a deal page (0.17.0, `forecast.enabled`): the effective category as a badge with its source
 * ("from stage", "set by ‹name› on ‹date›", "from the outcome"), *Change* and *History* (both on demand in
 * `crm-forecast-dialog`). R-1: a viewer who does not read the deal owner's line sees "from stage" only, without a
 * category, Change or History. Stateless.
 *
 * @internal
 */
final readonly class ForecastDealBlock
{
    /**
     * Wires the collaborators.
     */
    public function __construct(private ForecastUi $f, private ForecastReaderInterface $reader, private PipelineDialogs $dialogs)
    {
    }

    /**
     * The variables of `forecast/_deal.html.twig`.
     *
     * @return array<string, mixed>
     */
    public function deal(string $dealId): array
    {
        $ui   = $this->f->ui;
        $view = $this->reader->dealForecast($dealId);
        if ($view->restricted) {
            return ['restricted' => true, 'category' => null, 'source' => $ui->trans('forecast.source.stage'), 'change' => null, 'history' => null, 'crm_dialog' => null];
        }
        $source = match ($view->source) {
            CategorySource::Override => $ui->trans('forecast.source.set_by', ['%name%' => $view->overriddenBy === null ? '—' : ($this->f->names()[$view->overriddenBy] ?? $view->overriddenBy), '%date%' => $view->overriddenAt instanceof DateTimeImmutable ? $view->overriddenAt->format('Y-m-d') : '—']),
            CategorySource::Outcome  => $ui->trans('forecast.source.outcome'),
            CategorySource::Stage    => $ui->trans('forecast.source.stage'),
            null                     => $ui->trans('forecast.not_in_forecast'),
        };
        $change  = $view->canOverride ? $this->dialogs->opener('edit', 'forecast.override.change', 'nowo_crm_kit_forecast_override', ['id' => $dealId], 'crm-forecast-change-open', 'secondary') : null;
        $history = $view->canHistory ? $this->dialogs->opener('custom', 'forecast.history.open', 'nowo_crm_kit_forecast_history', ['id' => $dealId], 'crm-forecast-history-open', 'secondary') : null;

        return [
            'restricted' => false,
            'category'   => $view->category instanceof ForecastCategory ? ['value' => $view->category->value, 'label' => $ui->trans('forecast.category.' . $view->category->value)] : null,
            'source'     => $source,
            'reason'     => $view->reason?->value,
            'change'     => $change,
            'history'    => $history,
            'crm_dialog' => $change instanceof Action || $history instanceof Action ? $this->dialogs->shell('forecast.override.title') : null,
        ];
    }
}
