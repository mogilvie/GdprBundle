# GDPR Bundle

A bundle to aid with the General Data Protection Regulation requirements. 

Features include:

- Version 4 supports Symfony 6.4 and 7.4 and requires PHP 8.2 or later.
- Provides annotation for adding to entity parameter doc blocks - this method is being deprecated.
- Uses a PersonalData object and data transformers.
- Records values for Data Protection Impact Assessments of entity parameters.
- Uses SpecShaper\EncryptBundle to encrypt sensitive data

## Version History

### Version 4

Adds Symfony 7 support and requires `specshaper/encrypt-bundle` 5.x. EncryptBundle 5.x requires DoctrineBundle `^2.12 || ^3.0`. DoctrineBundle 2.12 and later 2.x releases require DBAL `^3.7 || ^4.0`. DoctrineBundle 3.x requires DBAL `^4.0`.

### Version 3
Updated for Symfony 5.4|6 and PHP8
### Version 2 
Version 2 uses a PersonalData entity to store the GDPR parameters associated with the personal data parameter.

A custom twig function can be used to:
- Decrypt any encrypted data
- Display current data in its correct format.
- Display deleted/aggregated/annonymised data once it has been sanitised

Version 2 Features:

- [x] Create a storage entity
- [x] Create twig templates for entity to handle displaying expired data.
- [x] Create a migration command to create new database fields, and convert PersonalData attributes to PersonalData entity rows.
- [x] Create disposal classes and service
- [ ] Create a command to dispose of data
- [ ] Implement a cron task to dispose of data
- [ ] Generate activity report
- [ ] Create consent forms
- [ ] Generate consent report
- [ ] Export data command

### Version 1
Version 1 of this project used annotations to classify entity parameter personal data.  
This unfortunately could not be extended to managing live data, it runs into problems where data
become expired. What should get displayed instead? How can live data status be reported with annotations?

Version 1 Features:
- [x] Generate a entity parameter coverage report.
- [x] Generate a summary report of all entity parameters and GDPR annotations.


## License

This bundle is under the [MIT license](LICENSE).

## About

GdprBundle has been written for [Parolla](https://www.parolla.ie) website
to encode users private data.

## Reporting an issue or a feature request

Issues and feature requests are tracked in the [GitHub issue tracker](https://github.com/mogilvie/GdprBundle/issues).

When reporting a bug, it may be a good idea to reproduce it in a basic project
built using the [Symfony Standard Edition](https://github.com/symfony/symfony-standard)
to allow developers of the bundle to reproduce the issue by simply cloning it
and following some steps.

# Installation

## Step 1: Download the bundle

Open a command console, enter your project directory and execute the
following command to install version 4 of this bundle.

```bash
composer require 'specshaper/gdpr-bundle:^4.0'
```

This command requires you to have Composer installed globally, as explained
in the [installation chapter](https://getcomposer.org/doc/00-intro.md)
of the Composer documentation.

### Upgrading from Doctrine DBAL 2.13

If your project's `composer.json` requires `"doctrine/dbal": "^2.13"`, update that constraint when installing GDPR Bundle 4. For a project using DoctrineBundle 2.x, run the following command from your project directory.

```bash
composer require 'specshaper/gdpr-bundle:^4.0' 'doctrine/dbal:^3.7' --with-all-dependencies
```

`--with-all-dependencies` (`-W`) lets Composer update related locked packages within the constraints in `composer.json`. The explicit `doctrine/dbal` requirement in the command replaces the incompatible `^2.13` constraint.

## Step 2: Enable the bundle

Register both bundles in `config/bundles.php` if they are missing.

```php
<?php
return [
    // ...
    SpecShaper\GdprBundle\SpecShaperGdprBundle::class => ['all' => true],
    SpecShaper\EncryptBundle\SpecShaperEncryptBundle::class => ['all' => true],
];
```

### Configure the bundle

Configure EncryptBundle to read the key from your environment.

```yaml
# config/packages/spec_shaper_encrypt.yaml

spec_shaper_encrypt:
    encrypt_key: '%env(SPEC_SHAPER_ENCRYPT_KEY)%'
    is_disabled: false
```

On a fresh install, generate a base64-encoded 256-bit key and set `SPEC_SHAPER_ENCRYPT_KEY` to that value. When upgrading an installation with existing encrypted data, use its current key.

```bash
php bin/console encrypt:genkey
```

Set `is_disabled: true` to disable encryption of new values.

Configure the routing to access the reports in dev environment only:  
```yaml
# config/routes/dev/spec_shaper_gdpr.yaml

   # ...
    spec_shaper_gdpr_reporting_coverage:
      path: /gdpr/reporting/coverage
      controller: SpecShaper\GdprBundle\Controller\ReportingController::coverageAction
      methods: GET

```

You should make sure that the /gdpr path is behind a firewall in your security settings.
```yml
# config/packages/security.yaml
    security:
        access_control:
            # ...
            - { path: ^/gdpr/, roles: [ROLE_SUPER_ADMIN] }
```

Add the personal_data doctrine type to doctrine
```yaml
# config/packages/doctrine.yaml
    doctrine:
        dbal:
            types:
                personal_data:  SpecShaper\GdprBundle\Types\PersonalDataType
```

## Step 3: Create the entities if using the new personal_data type.
Use the `personal_data` column type and pass the options.

Using legacy annotations:

```php
<?php
    // ...
    use Symfony\Component\Validator\Constraints as Assert;
    use SpecShaper\GdprBundle\Validator\Constraints as GdprAssert;
    use SpecShaper\GdprBundle\Model\PersonalData;
    // ...
    
    /**
     * Iban bank account number.
     * 
     * @GdprAssert\PersonalData({
     *     @Assert\NotBlank,
     *     @Assert\Iban
     * })
     *
     * @ORM\Column(type="personal_data", nullable=true, options={
     *     "format" = "STRING",
     *     "isSensitive"=false,
     *     "isEncrypted"=true,
     *     "idMethod"="INDIRECT",
     *     "basisOfCollection"="LEGITIMATE_INTEREST",
     *     "identifiableBy"="Can be used to identify an individual if compared with third party database",
     *     "providedBy"="The employee, the employer",
     *     "purposeFor"="Used to pay employees by SEPA",
     *     "retainFor"="P6Y",
     *     "disposeBy"="SET_NULL",
     *     "methodOfReceipt"={"HTTPS"},
     *     "receiptProtection"={"TSS"},
     *     "methodOfReturn"={"HTTPS", "PDF"},
     *     "returnProtection"={"TSS","ENCRYPTED_PDF"}
     * })
     */
    protected PersonalData $iban;
   
```

Using PHP attributes:

```php

    #[GdprAssert\PersonalData(new IreAssert\ValidPPS(groups: ['revenue']))]
    #[ORM\Column(type: 'personal_data', nullable: true, options: [
        'format' => 'STRING',
        'isSensitive' => false,
        'isEncrypted' => true,
        'basisOfCollection' => 'LEGITIMATE_INTEREST',
        'identifiableBy' => 'Can be used to identify an individual with tax records',
        'providedBy' => 'The employee, revenue, the employer',
        'purposeFor' => 'Used to submit tax returns to revenue and to employee',
        'retainFor' => 'P6Y',
        'disposeBy' => 'SET_NULL',
        'methodOfReceipt' => ['HTTPS'],
        'receiptProtection' => ['TSS'],
        'methodOfReturn' => ['HTTPS', 'PDF'],
        'returnProtection' => ['TSS', 'ENCRYPTED_PDF'],
    ])]
    protected ?PersonalData $taxNumber;
```

Or with multiple Assertions use nested attributes
```php
    #[GdprAssert\PersonalData([
        new Assert\Iban(groups: ['bank_account']),
        new Assert\NotBlank(groups: ['bank_account']),
    ])]

```
Look at the [PersonalData](./Model/PersonalData.php) object constants for the full range of options available.

The PersonalData field can be validated from within the entity by wrapping regular constraints within the PersonalData constraint.

## Step 4: Converting your database.

Use the command below to update your database. `gdpr:update` uses Doctrine DBAL 3 schema APIs and requires DBAL 3.x.

```
$bin/console gdpr:update
```

The command will find all Column annotations of type personal_data and convert the stored value to a PersonalData object.

Use the command option 'tables' to convert specific tables and fields.  
You can enter a class, to search every property in the class. Or for specific class properties
then append the property name. You can also append multiple classes.
```
$ bin/console gdpr:update -t AppBundle/Entity/BankDetails
$ bin/console gdpr:update -t AppBundle/Entity/BankDetails:iban
$ bin/console gdpr:update -t AppBundle/Entity/BankDetails -t AppBundle/Entity/User:firstName
```

### Encrypt stored personal data with `gdpr:reencrypt`

Use this command to encrypt any plaintext in existing `personal_data` fields. It
takes the encryption setting from the Doctrine mapping, falling back to the
stored `PersonalData` setting when the mapping omits it. The command preserves
retention settings and dates.

```sh
php bin/console gdpr:reencrypt 'App\Entity\Employee' email --dry-run
php bin/console gdpr:reencrypt 'App\Entity\Employee' email
```

Omit the field to process the selected entity, or omit both arguments to process
all eligible fields in the default entity manager. Use `--em` to select another
entity manager. The default repair mode skips existing ciphertext and can be
run repeatedly.

For key rotation, take a backup and pause application writes while rotating and
switching the configured key. Use a restricted local file containing the
base64-encoded key. Keep the encryption method and associated data unchanged.

```sh
php bin/console gdpr:reencrypt --new-key-file=/path/to/new.key --dry-run
php bin/console gdpr:reencrypt --new-key-file=/path/to/new.key
```

With `--new-key-file`, leave the previous key configured until the command
succeeds. If the new key is already configured, use `--previous-key-file`
instead. Rotation processes existing ciphertext even if a field's encryption
setting has since been disabled. A failed run rolls back the selected changes.
AES-GCM rotation can recognize values already encrypted with the destination key. For legacy AES-CBC,
ensure all selected ciphertext uses the previous key and run a successful
rotation only once. AES-CBC cannot authenticate the previous key or reliably
distinguish an encrypted empty value from a decryption failure, so the command
rolls back if it encounters an empty result.


## Step 5: Use in forms

Use the PersonalDataType in forms. Note that this is different from the doctrine PersonalDataType.

```php
<?php
// ...
use SpecShaper\GdprBundle\Form\Type\PersonalDataType;
    
    // ...
    $builder    
        ->add('iban', PersonalDataType::class, array(
            'required' => true,
            'label' => 'label.iban',
            'attr' => array(
                'placeholder' => 'placeholder.aValidInternationalBankAccountNumber'
            )
        ))
        ;
```

In most cases you validate the entered value in the enitity using the PersonalData constraint to wrap other constraints. This is because the submitted data has been through the data transformer.

If you are validating in the form then you do not need to use the PersonalData constraint. Just use your constraints as normal.

```php
<?php
// ...
use SpecShaper\GdprBundle\Form\Type\PersonalDataType;
    
    // ...
    $builder    
        ->add('iban', PersonalDataType::class, array(
            'required' => true,
            'label' => 'label.iban',
            'attr' => array(
                'placeholder' => 'placeholder.aValidInternationalBankAccountNumber'
            ),
            'constraints' => array(
                new Iban()
            )
        ))
        ;
```

## Step 5: Decrypt in templates
To view your data in a twig template:
```
{{ employee.bankAccount.iban }}
```
This will call the toString method of the PersonalData object, which will convert the data to its format as set in the entity field
annotation.  

If you want to access the data without any default conversion then use:
```
{{ employee.bankAccount.iban.data }}
```
If you query a repository using a select method, or get an array result 
then the doctrine onLoad event subscriber will not decyrpt any encrypted
values.

In this case, use the twig_filter to decrypt your value when rendering.

```
{{ employee.bankAccount.iban | personal_data }}
```
Todo: Use the twig_filter for personal_data to pass rendering options:
```
{{ employee.bankAccount.iban.data | personal_data("date", "d M Y") }}
{{ employee.salary.data | personal_data("currency", "EUR") }}
{{ employee.height.data | personal_data("decimal", 2) }}
```

## Step 6: Decrypt in repository
The problem with encrypting data in the DB is that it can no longer be used
for ordering or searching.

We use a trait in the entity repositories to provide common functions for dealing 
with PersonalData objects.  

```php
<?php
// src/AppBundle/Repository/Traits/GdprTrait.php

namespace AppBundle\Repository\Traits;

use SpecShaper\EncryptBundle\Encryptors\EncryptorInterface;
use SpecShaper\GdprBundle\Utils\Sorter;

/**
 * Trait GdprTrait
 *
 * Trait to provide common functions for encrypted fields in a repository.
 * - Decrypt & concatenate first and last name
 * - Sort by two fields.
 *
 * @package AppBundle\Repository\Traits
 */
trait GdprTrait
{
    protected EncryptorInterface $encryptor;

    /**
     * Setter injection Encryptor into repository.
     */
    public function setEncryptor(EncryptorInterface $encryptor): EncryptorInterface
    {
        $this->encryptor = $encryptor;
        return $this;
    }

    /**
     * Get the Encryptor.
     */
    public function getEncryptor(): EncryptorInterface
    {
        return $this->encryptor;
    }

    /**
     * Function to concat two encrypted values into one new value.
     */
    public function concatToFullName(
         array &$collection, 
         ?string $firstNameField = 'firstName',
         ?string $lastNameField = 'lastName',
         ?string $outputField = 'fullName'
         ): array
         {

        foreach($collection as $key => $entity){
            $firstName = $this->getEncryptor()->decrypt($entity[$firstNameField]->getData());
            $lastName = $this->getEncryptor()->decrypt($entity[$lastNameField]->getData());
            $collection[$key][$firstNameField]->setData($firstName);
            $collection[$key][$lastNameField]->setData($lastName);
            $collection[$key][$outputField] = $firstName . ' ' . $lastName;
        }

        return $collection;
    }

    /**
     * Sort a array hydrated query result by two columns.
     */
    public function sortByTwoColumns(
        array &$result,
        ?string $firstOrder = 'employeeId',
        ?string$secondOrder = 'lastName'
        ): array
        {
            // Use SpecShaper\ThemeBundle\Util\Sorter:sortByTwoColumnsCallback as a callback
            usort($result, array(new Sorter($firstOrder, $secondOrder),'sortByTwoColumnsCallback'));
            return $result;
        }
  
}
```
The trait is used in the repository.

```php
<?php

namespace AppBundle\Repository;

use AppBundle\Repository\Traits\GdprTrait;

/**
 * EmployeeRepository
 *
 * This class was generated by the Doctrine ORM. Add your own custom
 * repository methods below.
 */
class EmployeeRepository extends \Doctrine\ORM\EntityRepository
{
    use GdprTrait;
    //....
}
```

Using a repository as a service, inject the encryptor during construction.

```php
<?php

namespace App\Repository;

use App\Entity\Organisation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SpecShaper\EncryptBundle\Encryptors\EncryptorInterface;

/**
 * OrganisationRepository
 */
class OrganisationRepository extends ServiceEntityRepository
{
    private EncryptorInterface $encryptor;
    
    public function __construct(ManagerRegistry $registry, EncryptorInterface $encryptor)
    {
        parent::__construct($registry, Organisation::class);
        $this->encryptor = $encryptor;
    }
    //....    
}
```

Alternatively, use the setter in the controller.
```php
<?php

namespace AppBundle\Controller;

use AppBundle\Entity\Employee;
use SpecShaper\EncryptBundle\Encryptors\EncryptorInterface;

/**
 * Employee controller.
 *
 * @Route("/employee")
 */
class EmployeeController extends Controller
{
    /**
     * Lists all Employee entities.
     *
     * @Route("/{id}/all", name="employee_all")
     * @Method("GET")
     */
    public function allAction(EncryptorInterface $encryptor)
    {
        $employee = $this->getDoctrine()
            ->getRepository(Employee::class)
            ->setEncryptor($encryptor)
            ->findAll();
    }
}
```

## Step 7: Reporting

### Coverage Report

Access the coverage report by navigating your browser to '\gdpr\reporting\coverage'.  

This will serve an excel file that contains all the entities and parameters managed by the entity manager.
If any of the parameters contain the "personal_data" column type it will also list each of the attributes values.

Note that at the moment we are only pulling information from the default entity manager. I need to
improve the coverage report to get all entityManagers.

### History Report
@todo Not yet written.

A report of log entries for:
- PersonalData object creation and updates.
- PersonalData object disposal.
- PersonalData objects exported.
