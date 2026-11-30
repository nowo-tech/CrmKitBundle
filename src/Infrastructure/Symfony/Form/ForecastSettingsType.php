<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use DateTimeZone;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_combine;
use function range;

/**
 * The forecast fieldset of the settings page (0.17.0, `manage`): fiscal start month and time zone (each read-only
 * "set by the host" while the tenant calendar answers it: `host_fiscal`, `host_zone`), reason required for an
 * override, and the years closed-period snapshots are kept.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class ForecastSettingsType extends AbstractType
{
    use FormOptionsTrait;

    /** Most years a snapshot may be kept. */
    public const MAX_SNAPSHOT_YEARS = 10;

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $months = [];
        foreach (range(1, 12) as $month) {
            $months['forecast.month.' . $month] = $month;
        }
        $zones = DateTimeZone::listIdentifiers();
        $this->withBuilder($builder, function () use ($options, $months, $zones): void {
            $hostFiscal = $options['host_fiscal'] === true;
            $hostZone   = $options['host_zone'] === true;
            $this->addTypedField('fiscal_start_month', ChoiceType::class, ['label' => 'forecast.settings.fiscal_start_month', 'choices' => $months, 'disabled' => $hostFiscal, 'help' => $hostFiscal ? 'forecast.settings.set_by_host' : 'forecast.settings.fiscal_help']);
            $this->addTypedField('time_zone', ChoiceType::class, ['label' => 'forecast.settings.time_zone', 'choices' => array_combine($zones, $zones), 'required' => false, 'placeholder' => 'forecast.settings.default_zone', 'choice_translation_domain' => false, 'disabled' => $hostZone, 'help' => $hostZone ? 'forecast.settings.set_by_host' : null]);
            $this->addTypedField('reason_required', CheckboxType::class, ['attr' => ['class' => ''], 'label' => 'forecast.settings.reason_required', 'required' => false]);
            $this->addTypedField('snapshot_years', IntegerType::class, ['label' => 'forecast.settings.snapshot_years', 'attr' => ['min' => 1, 'max' => self::MAX_SNAPSHOT_YEARS]]);
            $this->addTypedField('version', HiddenType::class, []);
        });
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_forecast_settings`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_forecast_settings',
            'host_zone'          => false,
            'host_fiscal'        => false,
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
    }

    /**
     * Field names `crm_forecast_settings[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_forecast_settings';
    }
}
