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
 * The filters of the goals page (0.17.0, GET): period kind, metric, assignee kind, team and the rows per page; the
 * period key travels as a hidden field.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class GoalFilterType extends AbstractType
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
            $this->addTypedField('kind', ChoiceType::class, ['label' => 'forecast.filter.kind', 'choices' => $options['kinds'], 'required' => true]);
            $this->addTypedField('metric', ChoiceType::class, ['label' => 'goal.form.metric', 'choices' => $options['metrics'], 'required' => false, 'placeholder' => 'goal.filter.any_metric']);
            $this->addTypedField('assignee', ChoiceType::class, ['label' => 'goal.form.assignee_kind', 'choices' => ['goal.assignee.actor' => 'actor', 'goal.assignee.team' => 'team'], 'required' => false, 'placeholder' => 'goal.filter.any_assignee']);
            if ($options['teams'] !== []) {
                $this->addTypedField('team', ChoiceType::class, ['label' => 'goal.form.team', 'choices' => $options['teams'], 'required' => false, 'placeholder' => 'goal.filter.any_team', 'choice_translation_domain' => false]);
            }
            $this->addTypedField('key', HiddenType::class, []);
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
            'metrics'            => [],
            'teams'              => [],
            'per_page'           => [],
            'allow_extra_fields' => true,
            'translation_domain' => TranslationDomain::NAME,
        ]);
        $resolver->setAllowedTypes('per_page', 'int[]');
    }

    /**
     * Field names `kind, metric, assignee, team, key, per_page`.
     */
    public function getBlockPrefix(): string
    {
        return '';
    }
}
