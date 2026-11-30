<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Domain\Enum\ForecastCategory;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\CrmKitBundle\Domain\Value\OverrideReason;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A deal's forecast category (0.17.0): the category a person may choose or "From the stage" (clears the override), the
 * reason (required when the tenant's settings say so) and the override row's version.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class ForecastOverrideType extends AbstractType
{
    use FormOptionsTrait;

    /** The choice value that clears the override. */
    public const FROM_STAGE = 'stage';

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = ['forecast.override.from_stage' => self::FROM_STAGE];
        foreach (ForecastCategory::choosable() as $category) {
            $choices['forecast.category.' . $category->value] = $category->value;
        }
        $this->withBuilder($builder, function () use ($options, $choices): void {
            $this->addTypedField('category', ChoiceType::class, ['label' => 'forecast.override.category', 'choices' => $choices, 'expanded' => true]);
            $this->addTypedField('reason', TextareaType::class, ['label' => $options['reason_required'] === true ? 'forecast.override.reason_required' : 'forecast.override.reason', 'required' => $options['reason_required'] === true, 'attr' => ['rows' => 3, 'maxlength' => OverrideReason::MAX]]);
            $this->addTypedField('version', HiddenType::class, []);
        });
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_forecast`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_forecast',
            'reason_required'    => false,
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
    }

    /**
     * Field names `crm_forecast[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_forecast';
    }
}
