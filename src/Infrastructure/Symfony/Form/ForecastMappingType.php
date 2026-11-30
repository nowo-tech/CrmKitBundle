<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The forecast category of each open stage of a deal funnel (0.17.0, `manage`): one select `s<n>` per stage (the
 * chosen category, or "Pipeline (default)" for no mapping) and the mapping row's version `v<n>`; `<n>` is the stage's
 * position in the `stages` option (label => stage id), so no record id becomes a field name.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class ForecastMappingType extends AbstractType
{
    use FormOptionsTrait;

    /** The choice value of a stage without a mapping. */
    public const DEFAULT = 'default';

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = ['forecast.mapping.default' => self::DEFAULT];
        foreach (ForecastCategory::choosable() as $category) {
            $choices['forecast.category.' . $category->value] = $category->value;
        }
        /** @var array<string, string> $stages */
        $stages = $options['stages'];
        $this->withBuilder($builder, function () use ($stages, $choices): void {
            $n = 0;
            foreach ($stages as $label => $id) {
                $this->addTypedField('s' . $n, ChoiceType::class, ['label' => (string) $label, 'translation_domain' => false, 'choices' => $choices, 'choice_translation_domain' => TranslationDomain::NAME]);
                $this->addTypedField('v' . $n, HiddenType::class, []);
                ++$n;
            }
        });
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_forecast_mapping`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_forecast_mapping',
            'stages'             => [],
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
    }

    /**
     * Field names `crm_forecast_mapping[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_forecast_mapping';
    }
}
