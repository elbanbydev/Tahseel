<?php

declare(strict_types=1);

namespace Tahseel\Data;

use Tahseel\Exceptions\InvalidPaymentRequestException;

/**
 * The payer. Paymob requires billing data on every intention, so unused
 * address fields are sent as "NA" exactly as its documentation instructs.
 */
final readonly class Customer
{
    public function __construct(
        public string $firstName,
        public string $lastName,
        public string $phone,
        public ?string $email = null,
        public ?string $street = null,
        public ?string $building = null,
        public ?string $floor = null,
        public ?string $apartment = null,
        public ?string $city = null,
        public ?string $state = null,
        public string $country = 'EGY',
        public ?string $postalCode = null,
    ) {
        if (trim($firstName) === '') {
            throw new InvalidPaymentRequestException('A customer needs a first name.');
        }

        if (trim($phone) === '') {
            throw new InvalidPaymentRequestException('A customer needs a phone number.');
        }

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidPaymentRequestException(sprintf('Customer email [%s] is not a valid address.', $email));
        }

        if (preg_match('/^[A-Z]{3}$/', $country) !== 1) {
            throw new InvalidPaymentRequestException(sprintf('Country [%s] must be a 3-letter ISO 3166-1 alpha-3 code.', $country));
        }
    }

    /**
     * @return array<string, string>
     */
    public function toBillingData(): array
    {
        return [
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'email' => $this->email ?? 'NA',
            'phone_number' => $this->phone,
            'street' => $this->street ?? 'NA',
            'building' => $this->building ?? 'NA',
            'floor' => $this->floor ?? 'NA',
            'apartment' => $this->apartment ?? 'NA',
            'city' => $this->city ?? 'NA',
            'state' => $this->state ?? 'NA',
            'country' => $this->country,
            'postal_code' => $this->postalCode ?? 'NA',
        ];
    }
}
