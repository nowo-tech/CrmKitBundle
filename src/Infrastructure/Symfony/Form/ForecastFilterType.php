<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The filters of the forecast page and of its drill-down (0.17.0, GET): period kind, funnel, currency; the drill-down
 * also the category and the rows per page. The period key, the scope and the line travel as hidden fields so a filter
 * keeps the period and the cell (the drill-down passes no `kinds`: its kind is hidden too).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class ForecastFilterType extends AbstractType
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
            if ($options['kinds'] !== []) {
                $this->addTypedField('kind', ChoiceType::class, ['label' => 'forecast.filter.kind', 'choices' => $options['kinds'], 'required' => true]);
            }
            if ($options['categories'] !== []) {
                $this->addTypedField('category', ChoiceType::class, ['label' => 'forecast.filter.category', 'choices' => $options['categories'], 'required' => true]);
            }
            $this->addTypedField('funnel', ChoiceType::class, ['label' => 'deal.funnel', 'choices' => $options['funnels'], 'required' => false, 'placeholder' => 'deal.filter.any_funnel', 'choice_translation_domain' => false]);
            $this->addTypedField('currency', ChoiceType::class, ['label' => 'forecast.filter.currency', 'choices' => $options['currencies'], 'required' => false, 'placeholder' => $options['any_currency'] === true ? 'forecast.filter.any_currency' : 'forecast.filter.first_currency', 'choice_translation_domain' => false]);
            /** @var list<string> $hidden */
            $hidden = $options['hidden'];
            foreach ($hidden as $name) {
                $this->addTypedField($name, HiddenType::class, []);
            }
            /** @var list<int> $perPage */
            $perPage = $options['per_page'];
            if ($perPage !== []) {
                $this->addTypedField('per_page', ChoiceType::class, FilterType::perPageOptions($perPage));
            }
        });
    }

    /**
     * Array data, no CSRF (a GET filter).
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => false,
            'method'             => 'GET',
            'kinds'              => [],
            'categories'         => [],
            'funnels'            => [],
            'currencies'         => [],
            'any_currency'       => false,
            'hidden'             => [],
            'per_page'           => [],
            'allow_extra_fields' => true,
            'translation_domain' => TranslationDomain::NAME,
        ]);
        // The deals of a cell: without a currency they are of every one, not of the most used one (0.23.0).
        $resolver->setAllowedTypes('any_currency', 'bool');
        $resolver->setAllowedTypes('per_page', 'int[]');
        $resolver->setAllowedTypes('hidden', 'string[]');
    }

    /**
     * Field names `kind, category, funnel, currency, per_page` and the hidden `key, scope, id`.
     */
    public function getBlockPrefix(): string
    {
        return '';
    }
}
