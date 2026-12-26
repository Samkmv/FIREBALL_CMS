<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/Support/AddressNormalizer.php';
require_once __DIR__ . '/../src/Support/AddressMatcher.php';
require_once __DIR__ . '/../src/Repositories/AddressExclusionRepository.php';

use Fireball\Subscriptions\Repositories\AddressExclusionRepository;
use Fireball\Subscriptions\Support\AddressMatcher;
use Fireball\Subscriptions\Support\AddressNormalizer;

function addressAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$normalizer = new AddressNormalizer();
$matcher = new AddressMatcher();

$rule = ['id' => 1, 'is_active' => 1, ...$normalizer->normalizeRule('Октябрьская')];
addressAssert(
    $matcher->match($normalizer->normalizeRule('ул. Октябрьская, д. 10'), [$rule]) !== null,
    'A whole-street rule must match a house on that street.'
);
addressAssert(
    $matcher->match($normalizer->normalizeRule('УЛИЦА ОКТЯБРЬСКАЯ 10'), [$rule]) !== null,
    'Address matching must be case-insensitive.'
);
addressAssert(
    $matcher->match($normalizer->normalizeRule('  улица   Октябрьская,   10  '), [$rule]) !== null,
    'Repeated spaces and punctuation must not affect matching.'
);

$yoRule = ['id' => 2, 'is_active' => 1, ...$normalizer->normalizeRule('Ёлочная')];
addressAssert(
    $matcher->match($normalizer->normalizeRule('ул. Елочная 8'), [$yoRule]) !== null,
    'Russian yo/e variants must normalize to the same street.'
);

$fullRule = ['id' => 3, 'is_active' => 1, ...$normalizer->normalizeRule('ул. Калинина, д. 12')];
addressAssert(
    $matcher->match($normalizer->normalizeRule('Улица Калинина 12'), [$fullRule]) !== null,
    'Street abbreviations must not affect full-address matching.'
);
addressAssert(
    $matcher->match($normalizer->normalizeRule('Калинина 13'), [$fullRule]) === null,
    'A full-address rule must not match another house.'
);
addressAssert(
    $matcher->match($normalizer->normalizeRule('Малая Калинина 12'), [$fullRule]) === null,
    'Structured comparison must not produce substring false positives.'
);

$inactiveRule = ['id' => 4, 'is_active' => 0, ...$normalizer->normalizeRule('Октябрьская')];
addressAssert(
    $matcher->match($normalizer->normalizeRule('Октябрьская 10'), [$inactiveRule]) === null,
    'Inactive exclusions must not block checkout.'
);

$avenueRule = ['id' => 5, 'is_active' => 1, ...$normalizer->normalizeRule('пр-т Мира 12')];
addressAssert(
    $matcher->match($normalizer->normalizeRule('проспект Мира, д. 12'), [$avenueRule]) !== null,
    'Avenue abbreviations must normalize consistently.'
);

$profileAddress = $normalizer->normalizeProfile([
    'street' => 'ул. Октябрьская',
    'house' => ' 15 ',
    'apartment' => '7',
]);
addressAssert(
    $profileAddress['normalized_street'] === 'октябрьская'
    && $profileAddress['normalized_house'] === '15'
    && $profileAddress['normalized_apartment'] === '7',
    'Structured profile fields must preserve normalized street, house, and apartment components.'
);

$apartments = ['id' => 6, 'is_active' => 1, ...$normalizer->normalizeRule('ул. Октябрьская, д. 15, 25, 24А, 25')];
addressAssert($apartments['rule_type'] === 'apartment' && $apartments['normalized_apartment'] === '24а,25', 'Apartment lists have a canonical order without duplicate numbers.');
addressAssert(
    $normalizer->normalizeRule('ул. Октябрьская 15, 24а, 25')['normalized_address'] === $apartments['normalized_address'],
    'Different list order and punctuation yield the same duplicate key.'
);
addressAssert(
    $normalizer->normalizeRule('ул. Октябрьская, д. 15', '25, 24А')['normalized_address'] === $apartments['normalized_address'],
    'The separate apartments field yields the same matching key.'
);
addressAssert($normalizer->normalizeRule('ул. Октябрьская, д. 15', '')['rule_type'] === 'address', 'An empty apartments field applies to the whole house.');
$repository = new AddressExclusionRepository();
foreach (['ул. Октябрьская, д. 15, 25', 'ул. Октябрьская, д. 15, кв. 25', 'ул. Октябрьская, д. 15 кв. 25'] as $legacyAddress) {
    addressAssert(
        $repository->formValues(['address' => $legacyAddress, ...$normalizer->normalizeRule($legacyAddress)])
            === ['address' => 'ул. Октябрьская, д. 15', 'apartments' => '25'],
        'Previously saved apartment rules are split into the two fields when edited.'
    );
}
foreach (['Октябрьская', 'Октябрьская 15, 24'] as $invalidAddress) {
    try {
        $normalizer->normalizeRule($invalidAddress, '25');
        addressAssert(false, 'The separate apartments field requires a house and no embedded apartment.');
    } catch (InvalidArgumentException $expected) {
        // The form indicates the required input format.
    }
}
addressAssert(
    $normalizer->normalizeRule('ул. Октябрьская, д. 15, кв. 25')['normalized_address']
        === $normalizer->normalizeRule('ул. Октябрьская 15, 25')['normalized_address'],
    'The existing explicit apartment syntax and the new comma syntax share a duplicate key.'
);
foreach (['24А' => true, '25' => true, '24' => false, '' => false] as $apartment => $expected) {
    $address = $normalizer->normalizeProfile(['street' => 'Ул. октябрьская', 'house' => '15', 'apartment' => $apartment]);
    addressAssert($matcher->matches($address, $apartments) === $expected, 'Only the requested apartments should match.');
}
addressAssert(!$matcher->matches(array_replace($profileAddress, ['normalized_house' => '16', 'normalized_apartment' => '25']), $apartments), 'A listed apartment at another house must not match.');
addressAssert($normalizer->normalizeRule('Октябрьская, 15, корп. 2, 25')['normalized_house'] === '15к2', 'The house suffix is parsed before the apartment list.');
addressAssert($normalizer->normalizeRule('40 лет Победы 15, 25')['normalized_street'] === '40 лет победы', 'Digits in street names are retained.');
foreach (['Октябрьская 15, 25,', 'Октябрьская 15, ошибка', 'Октябрьская 15, ' . str_repeat('7', 51)] as $invalid) {
    try {
        $normalizer->normalizeRule($invalid);
        addressAssert(false, 'An invalid apartment list must not become a whole-house rule.');
    } catch (InvalidArgumentException $expected) {
        // The admin form reports the validation error and keeps the entered address.
    }
}
addressAssert($normalizer->formatStreet(" \u{00a0}Ул.  ёЛОЧНАЯ ") === 'Ул. Ёлочная', 'Stored street uses standard capitalization and retains ё.');
addressAssert($normalizer->formatStreet('40  ЛЕТ ПОБЕДЫ') === '40 лет Победы', 'Connecting words are lowercased in numbered street names.');
addressAssert($normalizer->formatStreet('ПР-Т МИРА') === 'Пр-т Мира', 'Hyphenated address abbreviations are cased consistently.');
addressAssert($normalizer->formatStreet('Neue Straße am Park') === 'Neue Straße am Park', 'Existing mixed-case names remain readable in foreign addresses.');

echo "Subscription address exclusion unit tests passed.\n";
