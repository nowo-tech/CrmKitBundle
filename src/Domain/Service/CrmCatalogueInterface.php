<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Service;

/**
 * The configured catalogues (contract section 6.8): party roles (`roles.catalogue`), affiliation purposes
 * (`affiliations.purposes`) and, 0.19.0, contact languages (`contact_locales`). Role and purpose labels are the
 * translation keys `role.<key>` and `purpose.<key>` of the `NowoCrmKitBundle` domain; languages show their tag.
 */
interface CrmCatalogueInterface
{
    /**
     * The party role keys, configuration order.
     *
     * @return list<string>
     */
    public function roles(): array;

    /**
     * The affiliation purpose keys, configuration order.
     *
     * @return list<string>
     */
    public function purposes(): array;

    /**
     * 0.19.0: the languages a contact may prefer (`contact_locales`, canonical BCP 47 tags such as `es` or `pt-PT`),
     * configuration order; [] = any well-formed tag.
     *
     * @return list<string>
     */
    public function locales(): array;
}
