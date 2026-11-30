<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Count;

use function is_array;
use function is_string;

/**
 * What a HubSpot import reads (0.10.0): the objects, the lists (their names are HubSpot text, shown escaped and not
 * translated) and the duplicate policy; 0.12.0: the engagements (notes, calls, meetings, tasks) the configuration
 * imports; 0.14.0: the catalogue objects (products, line items) with `catalog.enabled`.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class HubSpotStartType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->withBuilder($builder, function () use ($options): void {
            $activities = is_array($options['activities']) ? $options['activities'] : [];
            $catalog    = is_array($options['catalog']) ? $options['catalog'] : [];
            $forecast   = is_array($options['forecast']) ? $options['forecast'] : [];
            // 0.12.0: with engagements on offer, an import may read engagements only (onto records of an earlier run).
            $this->addTypedField('objects', ChoiceType::class, ['label' => 'import.hubspot.form.objects', 'help' => 'import.hubspot.form.objects_help', 'multiple' => true, 'expanded' => true, 'required' => $activities === [] && $catalog === [] && $forecast === [], 'choices' => ['import.hubspot.object.companies' => 'companies', 'import.hubspot.object.contacts' => 'contacts'], 'constraints' => $activities === [] && $catalog === [] && $forecast === [] ? [new Count(min: 1)] : []]);
            if ($activities !== []) {
                $choices = [];
                foreach ($activities as $activity) {
                    $choices['import.hubspot.activity.' . (is_string($activity) ? $activity : '')] = is_string($activity) ? $activity : '';
                }
                $this->addTypedField('activities', ChoiceType::class, ['label' => 'import.hubspot.form.activities', 'help' => 'import.hubspot.form.activities_help', 'multiple' => true, 'expanded' => true, 'required' => false, 'choices' => $choices]);
            }
            if ($catalog !== []) {
                // 0.14.0: products and line items (line items attach to the deals an import brought in).
                $choices = [];
                foreach ($catalog as $kind) {
                    $choices['import.hubspot.catalog.' . (is_string($kind) ? $kind : '')] = is_string($kind) ? $kind : '';
                }
                $this->addTypedField('catalog', ChoiceType::class, ['label' => 'import.hubspot.form.catalog', 'help' => 'import.hubspot.form.catalog_help', 'multiple' => true, 'expanded' => true, 'required' => false, 'choices' => $choices]);
            }
            if ($forecast !== []) {
                // 0.17.0 (T061): the owners' teams and the goal targets (forecast.enabled, import.hubspot.goals).
                $choices = [];
                foreach ($forecast as $kind) {
                    $choices['import.hubspot.forecast.' . (is_string($kind) ? $kind : '')] = is_string($kind) ? $kind : '';
                }
                $this->addTypedField('forecast', ChoiceType::class, ['label' => 'import.hubspot.forecast.label', 'help' => 'import.hubspot.forecast.help', 'multiple' => true, 'expanded' => true, 'required' => false, 'choices' => $choices]);
            }
            if ($options['lists'] !== []) {
                $this->addTypedField('lists', ChoiceType::class, ['label' => 'import.hubspot.form.lists', 'help' => 'import.hubspot.form.lists_help', 'multiple' => true, 'expanded' => true, 'required' => false, 'choices' => $options['lists'], 'choice_translation_domain' => false, 'constraints' => [new Count(max: 50)]]);
            }
            $this->addTypedField('policy', ChoiceType::class, ['label' => 'import.form.policy', 'choices' => ['import.policy.skip' => 'skip', 'import.policy.update' => 'update']]);
        });
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_hubspot_start`; `lists`: list name => list id; `activities` (0.12.0): the
     * engagement kinds on offer; `catalog` (0.14.0): the catalogue objects on offer; `forecast` (0.17.0): `teams` and
     * `goals` when on offer.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_hubspot_start',
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
            'lists'              => [],
            'activities'         => [],
            'catalog'            => [],
            'forecast'           => [],
        ]);
        $resolver->setAllowedTypes('activities', 'string[]');
        $resolver->setAllowedTypes('catalog', 'string[]');
        $resolver->setAllowedTypes('forecast', 'string[]');
    }

    /**
     * Field names `crm_hubspot_start[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_hubspot_start';
    }
}
