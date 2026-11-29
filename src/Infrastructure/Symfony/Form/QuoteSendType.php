<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Application\Quote\QuoteSendInput;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\CrmKitBundle\Domain\Value\CrmOutgoingMail;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Sending a quote (0.16.0): recipient, name, subject and message (prefilled with the translated defaults; the answer
 * link and the PDF are added by the kit) and the language of the PDF.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class QuoteSendType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->withBuilder($builder, function (): void {
            $this->addTypedField('to', EmailType::class, ['label' => 'quote.send.to', 'attr' => ['maxlength' => 254, 'autocomplete' => 'off']]);
            $this->addTypedField('to_name', TextType::class, ['label' => 'quote.send.to_name', 'required' => false, 'attr' => ['maxlength' => 200]]);
            $this->addTypedField('subject', TextType::class, ['label' => 'quote.send.subject', 'attr' => ['maxlength' => CrmOutgoingMail::MAX_SUBJECT]]);
            $this->addTypedField('message', TextareaType::class, ['label' => 'quote.send.message', 'help' => 'quote.send.message_help', 'attr' => ['rows' => 7, 'maxlength' => QuoteSendInput::MAX_MESSAGE]]);
            $choices = [];
            foreach (QuoteSendInput::LOCALES as $locale) {
                $choices['quote.locale.' . $locale] = $locale;
            }
            $this->addTypedField('locale', ChoiceType::class, ['label' => 'quote.send.locale', 'choices' => $choices]);
        });
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_quote_send`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_quote_send',
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
    }

    /**
     * Field names `crm_quote_send[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_quote_send';
    }
}
