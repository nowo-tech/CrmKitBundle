<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Application\Quote\QuoteInput;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The texts of a quote draft (0.16.0): the number series (a picker only when the organisation has several; option
 * `series`: label => key), title, validity date, terms; on edit the version. The domain validates every value.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class QuoteType extends AbstractType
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
            if ($options['series'] !== []) {
                $this->addTypedField('series', ChoiceType::class, ['label' => 'quote.form.series', 'choices' => $options['series'], 'choice_translation_domain' => false]);
            }
            $this->addTypedField('title', TextType::class, ['label' => 'quote.form.title', 'attr' => ['maxlength' => QuoteInput::MAX_TITLE]]);
            $this->addTypedField('valid_until', DateType::class, ['label' => 'quote.form.valid_until', 'widget' => 'single_text', 'input' => 'string']);
            $this->addTypedField('terms', TextareaType::class, ['label' => 'quote.form.terms', 'required' => false, 'attr' => ['rows' => 5, 'maxlength' => QuoteInput::MAX_TERMS]]);
            if ($options['versioned'] === true) {
                $this->addTypedField('version', HiddenType::class, []);
            }
        });
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_quote`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_quote',
            'versioned'          => false,
            'series'             => [],
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
    }

    /**
     * Field names `crm_quote[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_quote';
    }
}
