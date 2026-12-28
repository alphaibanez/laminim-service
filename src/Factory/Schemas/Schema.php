<?php

namespace Lkt\Factory\Schemas;

use Lkt\Attributes\AppUse;
use Lkt\Attributes\Deprecated;
use Lkt\Attributes\Experimental;
use Lkt\Attributes\LaminimUse;
use Lkt\Attributes\Recommended;
use Lkt\Attributes\Remember;
use Lkt\Attributes\Stable;
use Lkt\Debug\VarDumper;
use Lkt\Factory\Fields\Enums\ComposedValueFeedType;
use Lkt\Factory\Fields\Enums\OnParentDrop;
use Lkt\Factory\Fields\Interfaces\Field;
use Lkt\Factory\Instance\Enums\RetrieveDataMode;
use Lkt\Factory\Instance\Interfaces\Item;
use Lkt\Factory\Instantiator\Enums\FieldFilterMode;
use Lkt\Factory\Instantiator\Helpers\QueryBuilderHelper;
use Lkt\Factory\Instantiator\Instances\BatchActions;
use Lkt\Factory\Instantiator\Instantiator;
use Lkt\Factory\Schemas\ComputedFields\AbstractComputedField;
use Lkt\Factory\Schemas\Enums\OnNonWritableSaveAttempt;
use Lkt\Factory\Schemas\Enums\SchemaContext;
use Lkt\Factory\Schemas\Exceptions\DuplicatedAccessPolicyDefinitionException;
use Lkt\Factory\Schemas\Exceptions\InvalidComponentException;
use Lkt\Factory\Schemas\Exceptions\InvalidTableException;
use Lkt\Factory\Schemas\Exceptions\SchemaNotDefinedException;
use Lkt\Factory\Schemas\Exceptions\UndefinedAccessPolicyException;
use Lkt\Factory\Schemas\Fields\BooleanField;
use Lkt\Factory\Schemas\Fields\ColorField;
use Lkt\Factory\Schemas\Fields\ConstantValueField;
use Lkt\Factory\Schemas\Fields\DateTimeField;
use Lkt\Factory\Schemas\Fields\FileField;
use Lkt\Factory\Schemas\Fields\FloatField;
use Lkt\Factory\Schemas\Fields\ForeignKeysField;
use Lkt\Factory\Schemas\Fields\IntegerField;
use Lkt\Factory\Schemas\Fields\JSONField;
use Lkt\Factory\Schemas\Fields\MethodGetterField;
use Lkt\Factory\Schemas\Fields\PivotField;
use Lkt\Factory\Schemas\Fields\RelatedField;
use Lkt\Factory\Schemas\Fields\RelatedKeysField;
use Lkt\Factory\Schemas\Fields\RelatedKeysMergeField;
use Lkt\Factory\Schemas\Fields\StringField;
use Lkt\Factory\Schemas\Fields\ValueListField;
use Lkt\Factory\Schemas\ValueObjects\AccessPolicy;
use Lkt\Factory\Schemas\ValueObjects\AccessPolicyUsage;
use Lkt\Factory\Schemas\ValueObjects\ItemToI18nPolicy;
use Lkt\Http\Response;
use Lkt\Instances\LktUser;
use Lkt\Locale\Locale;
use Lkt\QueryBuilding\Query;
use Lkt\QueryBuilding\Where;
use Lkt\WebItems\Enums\WebItemAction;
use Lkt\WebItems\Enums\WebItemActionHook;
use Lkt\WebItems\WebItemActionHookHandler;
use function Lkt\Tools\Arrays\getArrayFirstPosition;
use function Lkt\Tools\Pagination\getTotalPages;
use function Lkt\Tools\Parse\clearInput;
use function Lkt\Tools\Reflection\runCallable;

final class Schema
{
    /** @var Schema[] */
    private static array $stack = [];

    protected string $slugPattern = '';

    /** @var AccessPolicy[] */
    protected array $accessPolicies = [];

    protected string|null $table = null;

    protected string|null $component = null;

    protected $databaseConnector = '';

    /** @var Field[] */
    protected $idFields = [];
    protected $idColumns = [];
    protected $idColumnsInTable = [];

    /** @var Field[] */
    protected $fields = [];

    // Pivot exclusive data
    protected bool $pivot = false;

    /** @var InstanceSettings */
    protected $instanceSettings;

    protected $countableField = '';
    protected int $itemsPerPage = 0;

    protected bool $registeredAsLib = false;

    protected string $ownershipField = '';
    protected string $includeDuplicatedTextInField = '';

    /**
     * @var WebItemActionHookHandler[]
     */
    protected array $webItemActionHookHandlers = [];

    protected SchemaContext $context;
    protected OnNonWritableSaveAttempt $onNonWritableSaveAttempt = OnNonWritableSaveAttempt::Ignore;
    protected DynamicDataSource|null $dynamicDataSource = null;

    #[LaminimUse]
    public function hasCodedDataContext(): bool
    {
        return $this->context === SchemaContext::CodedData;
    }

    #[LaminimUse]
    public function hasDynamicDataSourceContext(): bool
    {
        return $this->context === SchemaContext::DynamicDataSource;
    }

    #[LaminimUse]
    public function hasDynamicDataSourcePointerContext(): bool
    {
        return $this->context === SchemaContext::DynamicDataSourcePointer;
    }

    #[LaminimUse]
    public function hasDatabaseViewContext(): bool
    {
        return $this->context === SchemaContext::DatabaseView;
    }

    #[LaminimUse]
    public function getOnNonWritableSaveAttempt(): OnNonWritableSaveAttempt
    {
        return $this->onNonWritableSaveAttempt;
    }

    #[AppUse]
    public function setOwnershipField(string $fieldName): static
    {
        $this->ownershipField = $fieldName;
        return $this;
    }

    #[LaminimUse]
    public function getOwnershipField(): Field|null
    {
        if (!$this->ownershipField) return null;
        return $this->getField($this->ownershipField);
    }

    /**
     * @return array|Field|BooleanField|ColorField|ConstantValueField|DateTimeField|FileField|FloatField|ForeignKeysField|IntegerField|JSONField|MethodGetterField|PivotField|RelatedField|RelatedKeysField|RelatedKeysMergeField|StringField|ValueListField|null
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    #[LaminimUse]
    public function getUniqueFields(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            return method_exists($field, 'isUnique') && $field->isUnique();
        });
    }

    #[AppUse]
    public function setIncludeDuplicatedTextInField(string $fieldName): static
    {
        $this->includeDuplicatedTextInField = $fieldName;
        return $this;
    }

    #[LaminimUse]
    public function getIncludeDuplicatedTextInField(): StringField|JSONField|null
    {
        if (!$this->includeDuplicatedTextInField) return null;
        return $this->getField($this->includeDuplicatedTextInField);
    }

    /**
     * @return Schema[]
     */
    #[LaminimUse]
    public static function getStack(): array
    {
        return self::$stack;
    }

    #[Deprecated]
    public static function getCount(): int
    {
        return count(self::$stack);
    }

    /**
     * @param Schema $schema
     * @return void
     */
    #[Stable]
    #[AppUse]
    public static function add(Schema $schema): void
    {
        $code = $schema->getComponent();
        self::$stack[$code] = $schema;
    }

    /**
     * @throws SchemaNotDefinedException
     */
    #[Stable]
    #[AppUse]
    #[LaminimUse]
    public static function get(string $code): self
    {
        if (!self::$stack[$code] instanceof Schema) {
            throw new SchemaNotDefinedException($code);
        }
        return self::$stack[$code];
    }

    /**
     * @throws SchemaNotDefinedException
     */
    #[AppUse]
    #[LaminimUse]
    public static function getFromTable(string $table): self
    {
        $result = array_filter(self::$stack, function (Schema $schema) use ($table) {
            return $schema->getTable() === $table;
        });

        if (count($result) > 0) {
            $result = reset($result);

            if (!$result instanceof Schema) {
                throw new SchemaNotDefinedException($table);
            }
            return $result;
        }
        throw new SchemaNotDefinedException($table);
    }

    public static function exists(string $code): bool
    {
        return self::$stack[$code] instanceof Schema;
    }

    /**
     * @param string $table
     * @param string $component
     * @return static
     * @throws InvalidComponentException
     * @throws InvalidTableException
     */
    public static function table(string $table, string $component): self
    {
        return new static($table, $component, false, SchemaContext::DatabaseData);
    }

    public static function readOnlyTable(string $table, string $component, OnNonWritableSaveAttempt $onNonWritableSaveAttempt = OnNonWritableSaveAttempt::Ignore): self
    {
        $r = new static($table, $component, false, SchemaContext::ReadOnlyDatabaseData);
        $r->onNonWritableSaveAttempt = $onNonWritableSaveAttempt;
        return $r;
    }


    public static function view(string $table, string $component, OnNonWritableSaveAttempt $onNonWritableSaveAttempt = OnNonWritableSaveAttempt::Ignore): self
    {
        $r = new static($table, $component, false, SchemaContext::DatabaseView);
        $r->onNonWritableSaveAttempt = $onNonWritableSaveAttempt;
        return $r;
    }


    public static function dynamicDataSource(string $component, DynamicDataSource $dynamicDataSource): self
    {
        $r = new static('', $component, false, SchemaContext::DynamicDataSource);
        $r->dynamicDataSource = $dynamicDataSource;
        return $r;
    }


    public static function codedData(string $component): self
    {
        return new static('_', $component, false, SchemaContext::CodedData);
    }

    /**
     * @param string $component
     * @return self
     * @throws InvalidComponentException
     * @throws InvalidTableException
     * @deprecated use more specifiq codedData instead
     */
    public static function local(string $component): self
    {
        return new static('_', $component, false, SchemaContext::CodedData);
    }

    /**
     * @param string $component
     * @return self
     * @throws InvalidComponentException
     * @throws InvalidTableException
     * @deprecated
     */
    public static function module(string $component): self
    {
        return new static('_', $component);
    }

    /**
     * @param string $table
     * @param string $component
     * @return static
     * @throws InvalidComponentException
     * @throws InvalidTableException
     */
    public static function pivotTable(string $table, string $component): self
    {
        return new static($table, $component, true, SchemaContext::DatabaseData);
    }

    /**
     * @param string $table
     * @param string $component
     * @param bool $isPivot
     * @throws InvalidComponentException
     * @throws InvalidTableException
     */
    public function __construct(string $table, string $component, bool $isPivot = false, SchemaContext $context = SchemaContext::DatabaseData)
    {
        if (!$table && $context === SchemaContext::DatabaseData) {
            throw new InvalidTableException();
        }

        if (!$component) {
            throw new InvalidComponentException();
        }

        $this->table = $table;
        $this->component = $component;
        $this->pivot = $isPivot;
        $this->context = $context;
        if (!$isPivot) {
            $debug = debug_backtrace()[1]['file'];
            $path = realpath($debug);
            $this->registeredAsLib = str_contains($path, '/vendor');
        }
    }

    public function addAccessPolicy(string|AccessPolicy|array $policy, array $availableFields = [], array $availableCompositionFields = []): static
    {
        $policies = $policy;
        if (!is_array($policies)) {
            $policies = [$policies];
        }
        foreach ($policies as $policy) {
            if (isset($this->accessPolicies[$policy])) {
                throw DuplicatedAccessPolicyDefinitionException::getInstance($this->getComponent(), $policy);
            }

            if (is_string($policy)) {
                $this->accessPolicies[$policy] = AccessPolicy::define($policy, $availableFields, $availableCompositionFields);
            } else {
                $this->accessPolicies[$policy->name] = $policy;
            }
        }

        return $this;
    }

    public function connectDynamicDataSource(array|null $args = null): static|null
    {
        if ($this->context === SchemaContext::DynamicDataSource) {
            return $this->dynamicDataSource->getSchema($this, $args);
        }
        return null;
    }

    public function getAccessPolicy(string $name): AccessPolicy
    {
        if (!isset($this->accessPolicies[$name])) {
            throw UndefinedAccessPolicyException::getInstance($this->getComponent(), $name);
        }

        return $this->accessPolicies[$name];
    }

    public function hasAccessPolicy(string $name): bool
    {
        return $this->accessPolicies[$name] instanceof AccessPolicy;
    }

    public function hasRelatedAccessPolicy(): bool
    {
        return $this->hasAccessPolicy('lkt-related');
    }

    public function isLib(): bool
    {
        return $this->registeredAsLib;
    }

    #[AppUse]
    public function setRelatedAccessPolicy(array $availableFields = [], array $availableCompositionFields = []): static
    {
        $policy = 'lkt-related';
        $this->accessPolicies[$policy] = AccessPolicy::define($policy, $availableFields, $availableCompositionFields);
        return $this;
    }

    public function getAccessPolicyForRelationalField(string|AccessPolicyUsage|AccessPolicy $accessPolicy, IntegerField|RelatedField|ForeignKeysField|PivotField|RelatedKeysField $field): ?AccessPolicy
    {
        if (is_string($accessPolicy)) $accessPolicy = $this->getAccessPolicy($accessPolicy);
        elseif ($accessPolicy instanceof AccessPolicyUsage) $accessPolicy = $this->getAccessPolicy($accessPolicy->name);

        $fieldAccessPolicy = $field->getAssociatedAccessPolicy($accessPolicy->name);
        if ($fieldAccessPolicy) {
            $associatedSchema = static::get($field->getComponent());
            return $associatedSchema->getAccessPolicy($fieldAccessPolicy);
        }
        return null;
    }


    #[AppUse]
    public function setCountableField(string $fieldName): self
    {
        $this->countableField = $fieldName;
        return $this;
    }

    #[LaminimUse]
    public function getCountableField(): string
    {
        return $this->countableField;
    }

    #[LaminimUse]
    public function hasCountableField(): bool
    {
        return $this->countableField !== '';
    }

    #[AppUse]
    public function setItemsPerPage(int $itemsPerPage): self
    {
        $this->itemsPerPage = $itemsPerPage;
        return $this;
    }

    public function getItemsPerPage(): int
    {
        return $this->itemsPerPage;
    }

    public function hasItemsPerPage(): bool
    {
        return $this->itemsPerPage > 0;
    }

    /**
     * @param InstanceSettings $config
     * @return $this
     */
    public function setInstanceSettings(InstanceSettings $config): self
    {
        $this->instanceSettings = $config;
        return $this;
    }

    /**
     * @return InstanceSettings|null
     */
    public function getInstanceSettings(): ?InstanceSettings
    {
        return $this->instanceSettings;
    }

    #[Recommended('0.1.20')]
    public function setFields(array $fields): self
    {
        $payload = [];
        foreach ($fields as $field) {
            $name = $field->getName();
            $payload[$name] = $field;
        }

        $this->fields = $payload;
        return $this;
    }


    /**
     * @param Field $field
     * @return $this
     * @throws \Exception
     */
    public function addField(Field $field): self
    {
        $name = $field->getName();
        if (isset($this->fields[$name]) && $this->fields[$name] instanceof Field) {
            throw new \Exception("Field '{$name}' already registered in schema '{$this->getComponent()}'");
        }
        $this->fields[$name] = $field;
        return $this;
    }


    /**
     * @param Field $field
     * @return $this
     * @throws \Exception
     */
    public function changeField(Field $field): self
    {
        $this->fields[$field->getName()] = $field;
        return $this;
    }

    /**
     * @return bool
     */
    public function isPivot(): bool
    {
        return $this->pivot === true;
    }

    public function isSameTablePivot(): bool
    {
        if (!$this->isPivot()) return false;

        $leftPivot = $this->getPivotLeftIdField();
        $rightPivot = $this->getPivotRightIdField();

        return $leftPivot && $rightPivot && $leftPivot->getComponent() === $rightPivot->getComponent();
    }

    /**
     * @return array<ForeignKeysField|PivotField|RelatedField|RelatedKeysField|RelatedKeysMergeField|StringField|BooleanField|ColorField|JSONField|DateTimeField|FileField|FloatField|IntegerField|MethodGetterField|ValueListField|ConstantValueField>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @deprecated 
     * @return array<RelatedKeysField>
     */
    public function getFieldsWithAppendForeignKeysName(): array
    {
        return array_filter($this->fields, function (Field $field) {
            return $field instanceof RelatedKeysField && $field->getAppendForeignKeysName() !== '';
        });
    }

    /**
     * @return array<ForeignKeysField|PivotField|RelatedField|RelatedKeysField|RelatedKeysMergeField|StringField|BooleanField|ColorField|JSONField|DateTimeField|FileField|FloatField|IntegerField|MethodGetterField|ValueListField|ConstantValueField>
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getAllFields(): array
    {
        $r = $this->fields;

        if ($this->instanceSettings instanceof InstanceSettings) {
            if ($this->instanceSettings->hasLegalExtendClass()) {
                $code = $this->instanceSettings->getClassToBeExtended()::COMPONENT;
                if ($code) {
                    $schema = Schema::get($code);
                    $fields = $schema->getAllFields();
                    foreach ($fields as $column => $field) {
                        if (!array_key_exists($column, $r)) {
                            $r[$column] = $field;
                        }
                    }
                }
            }

            if ($this->instanceSettings->hasBaseComponent()) {
                $baseSchema = Schema::get($this->instanceSettings->getBaseComponent());
                $fields = $baseSchema->getAllFields();
                foreach ($fields as $column => $field) {
                    if (!array_key_exists($column, $r)) {
                        $r[$column] = $field;
                    }
                }
            }
        }
        return $r;
    }

    /**
     * @return array<StringField|BooleanField|ColorField|JSONField|DateTimeField|FileField|FloatField|IntegerField|MethodGetterField|ValueListField|ConstantValueField>
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getNonRelationalFields(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            if (($field instanceof IntegerField && $field->isForeignKey())
                || $field instanceof ForeignKeysField
                || $field instanceof PivotField
                || $field instanceof RelatedField
                || $field instanceof RelatedKeysField
                || $field instanceof RelatedKeysMergeField) {
                return false;
            }
            return true;
        });
    }

    /**
     * @return array<ForeignKeysField|PivotField|RelatedField|RelatedKeysField|RelatedKeysMergeField>
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getRelationalFields(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            if (($field instanceof IntegerField && $field->isForeignKey())
                || $field instanceof ForeignKeysField
                || $field instanceof PivotField
                || $field instanceof RelatedField
                || $field instanceof RelatedKeysField
                || $field instanceof RelatedKeysMergeField) {
                return true;
            }
            return false;
        });
    }

    /**
     * @return array<Field>
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getOnParentDropCascadeFields(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            if (($field instanceof IntegerField && $field->isForeignKey())
                || $field instanceof ForeignKeysField
                || $field instanceof PivotField
                || $field instanceof RelatedField
                || $field instanceof RelatedKeysField
                || $field instanceof RelatedKeysMergeField) {
                return $field?->getOnInstanceUpdateValue() === OnParentDrop::Cascade;
            }
            return false;
        });
    }

    /**
     * @return array<ForeignKeysField|PivotField|RelatedField|RelatedKeysField|RelatedKeysMergeField|StringField|BooleanField|ColorField|JSONField|DateTimeField|FileField|FloatField|IntegerField|MethodGetterField|ValueListField>
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getMandatoryFields(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            return method_exists($field, 'isMandatory') ? $field->isMandatory() : false;
        });
    }

    public function getPivotLeftIdField(): IntegerField
    {
        $r = array_values(array_filter($this->getFields(), function (Field $field) {
            return $field instanceof IntegerField && $field->isLeftPivot();
        }));

        return reset($r);
    }

    public function getPivotRightIdField(): IntegerField
    {
        $r = array_values(array_filter($this->getFields(), function (Field $field) {
            return $field instanceof IntegerField && $field->isRightPivot();
        }));

        return reset($r);
    }

    /**
     * @return array<StringField|IntegerField>
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getChoiceFields(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            if (($field instanceof StringField || $field instanceof IntegerField) && $field->ableToChoose()) {
                return true;
            }
            return false;
        });
    }

    /**
     * @return array<StringField|IntegerField>
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getChoiceFieldsWithDefaultValue(): array
    {
        return array_filter($this->getChoiceFields(), function (StringField|IntegerField $field) {
            return $field->hasEmptyDefault();
        });
    }

    /**
     * @return Field[]
     */
    public function getSameTableFields(AccessPolicy|null $accessPolicy = null): array
    {
        $availableFields = null;
        if ($accessPolicy) {
            $availableFields = $accessPolicy->getAvailableFields();
        }

        return array_filter($this->getAllFields(), function (Field $field) use ($availableFields) {
            if ($field instanceof PivotField
                || $field instanceof RelatedField
                || $field instanceof RelatedKeysMergeField
                || $field instanceof AbstractComputedField
                || $field instanceof ConstantValueField) {
                return false;
            }

            if (is_array($availableFields)) return in_array($field->getName(), $availableFields);
            return true;
        });
    }

    /**
     * @return Field[]
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getFieldsWithDefaultValue(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            return $field->hasDefaultValue();
        });
    }

    /**
     * @return Field[]
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getFieldsToUpdateOnInstanceUpdate(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            if (method_exists($field, 'hasToSetCurrentTimeStampOnUpdate') && $field->hasToSetCurrentTimeStampOnUpdate() === true) {
                return true;
            }

            return false;
        });
    }

    /**
     * @param string $field
     * @param bool $searchComposed
     * @return null|Field|ForeignKeysField|PivotField|RelatedField|RelatedKeysField|RelatedKeysMergeField|StringField|BooleanField|ColorField|JSONField|DateTimeField|FileField|FloatField|IntegerField|MethodGetterField|ValueListField|ConstantValueField
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getField(string $field, bool $searchComposed = true): null|Field
    {
        $haystack = $this->getAllFields();
        if (isset($haystack[$field])) return $haystack[$field];

        // Check if column is configured
        $found = array_filter($this->getFields(), function (Field $f) use ($field) {
            return $f->getColumn() === $field;
        });
        if (count($found) > 0) return reset($found);

        // Catch foreign key cast to integer keys
        $l = strlen($field);
        $endsWithId = substr($field, $l - 2, 2) === 'Id';
        if ($endsWithId) {
            $keyWithoutId = substr($field, 0, $l - 2);
            if (isset($haystack[$keyWithoutId]) && $haystack[$keyWithoutId] instanceof IntegerField && $haystack[$keyWithoutId]->isForeignKey()) {
                return $haystack[$keyWithoutId];
            }
        }

        // Catch foreign keys ids
        $l = strlen($field);
        $endsWithIds = substr($field, $l - 3, 3) === 'Ids';
        if ($endsWithIds) {
            $keyWithoutIds = substr($field, 0, $l - 3);
            if (isset($haystack[$keyWithoutIds]) && (($haystack[$keyWithoutIds] instanceof IntegerField && $haystack[$keyWithoutIds]->isForeignKey()) || $haystack[$keyWithoutIds] instanceof PivotField)) {
                return $haystack[$keyWithoutIds];
            }
        }

        // Catch related keys append key
        foreach ($haystack as $fieldObj) {
            if ($fieldObj instanceof RelatedKeysField && $field === $fieldObj->getAppendForeignKeysName()) {
                return $haystack[$fieldObj->getName()];
            }
        }

        if ($searchComposed) {
            return $this->getComposedField($field);
        }
        return null;
    }

    public function hasField(string $fieldName): bool
    {
        return $this->getField($fieldName) !== null;
    }

    public function hasFieldDefined(string $fieldName): bool
    {
        if ($this->getInstanceSettings()?->hasBaseComponent()) {
            $baseDefined = (static::get($this->getInstanceSettings()->getBaseComponent()))->hasFieldDefined($fieldName);
            if ($baseDefined) return true;
        }
        $l = strlen($fieldName);
        $endsWithId = substr($fieldName, $l - 2, 2) === 'Id';
        if ($endsWithId) {
            $keyWithoutId = substr($fieldName, 0, $l - 2);
            if (isset($this->fields[$keyWithoutId]) && $this->fields[$keyWithoutId] instanceof IntegerField && $this->fields[$keyWithoutId]->isForeignKey()) {
                return $this->fields[$keyWithoutId] !== null;
            }
        }

        $l = strlen($fieldName);
        $endsWithIds = substr($fieldName, $l - 3, 3) === 'Ids';
        if ($endsWithIds) {
            $keyWithoutIds = substr($fieldName, 0, $l - 3);
            if (isset($this->fields[$keyWithoutIds]) && $this->fields[$keyWithoutIds] instanceof ForeignKeysField) {
                return $this->fields[$keyWithoutIds] !== null;
            }
        }

        // Catch related keys append key
        foreach ($this->fields as $fieldObj) {
            if ($fieldObj instanceof RelatedKeysField && $fieldName === $fieldObj->getAppendForeignKeysName()) {
                return is_object($this->fields[$fieldObj->getName()]);
            }
        }

        return $this->fields[$fieldName] !== null;
    }

    public function getFileField(string $field): ?FileField
    {
        $r = $this->getField($field);
        if ($r instanceof FileField) return $r;
        return null;
    }

    public function getStringField(string $field): ?StringField
    {
        $r = $this->getField($field);
        if ($r instanceof StringField) return $r;
        return null;
    }

    public function getIntegerField(string $field): ?IntegerField
    {
        $r = $this->getField($field);
        if ($r instanceof IntegerField) return $r;
        return null;
    }

    public function getFloatField(string $field): ?FloatField
    {
        $r = $this->getField($field);
        if ($r instanceof FloatField) return $r;
        return null;
    }

    public function getBooleanField(string $field): ?BooleanField
    {
        $r = $this->getField($field);
        if ($r instanceof BooleanField) return $r;
        return null;
    }

    public function getDateTimeField(string $field): ?DateTimeField
    {
        $r = $this->getField($field);
        if ($r instanceof DateTimeField) return $r;
        return null;
    }

    public function getColorField(string $field): ?ColorField
    {
        $r = $this->getField($field);
        if ($r instanceof ColorField) return $r;
        return null;
    }

    public function getEncryptField(string $field): ?StringField
    {
        $r = $this->getField($field);
        if ($r instanceof StringField && $r->isEncrypted()) return $r;
        return null;
    }

    public function getJSONField(string $field): ?JSONField
    {
        $r = $this->getField($field);
        if ($r instanceof JSONField) return $r;
        return null;
    }

    public function getConstantField(string $field): ?ConstantValueField
    {
        $r = $this->getField($field);
        if ($r instanceof ConstantValueField) return $r;
        return null;
    }


    public function getConcatField(string $field): StringField|null
    {
        $r = $this->getField($field);
        if ($r instanceof StringField && $r->isConcatenation()) return $r;
        return null;
    }

    /**
     * @return FileField[]
     */
    public function getFileFields(): array
    {
        return array_filter($this->getFields(), function ($field) {
            return $field instanceof FileField;
        });
    }

    public function getRelatedField(string $field): ?RelatedField
    {
        $r = $this->getField($field);
        if ($r instanceof RelatedField) return $r;
        return null;
    }

    public function getRelatedKeysField(string $field): ?RelatedKeysField
    {
        $r = $this->getField($field);
        if ($r instanceof RelatedKeysField) return $r;
        return null;
    }

    public function getKindOfRelatedField(string $field): null|RelatedField|RelatedKeysField|RelatedKeysMergeField
    {
        $r = $this->getField($field);
        if ($r instanceof RelatedField) return $r;
        if ($r instanceof RelatedKeysField) return $r;
        if ($r instanceof RelatedKeysMergeField) return $r;
        return null;
    }

    public function getForeignKeyField(string $field): IntegerField|null
    {
        $r = $this->getField($field);
        if ($field instanceof IntegerField && $field->isForeignKey()) return $r;
        return null;
    }

    public function getForeignKeysField(string $field): ?ForeignKeysField
    {
        $r = $this->getField($field);
        if ($r instanceof ForeignKeysField) return $r;
        return null;
    }

    public function getForeignKeysFieldPointingToComponent(string $component): ?ForeignKeysField
    {
        $results = $this->getFieldsPointingToComponent($component);
        foreach ($results as $result) {
            if ($result instanceof ForeignKeysField) return $result;
        }
        return null;
    }

    public function getPivotField(string $field): ?PivotField
    {
        $r = $this->getField($field);
        if ($r instanceof PivotField) return $r;
        return null;
    }

    /**
     * @return array<PivotField>
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getPivotFields(): array
    {
        return array_filter($this->getAllFields(), function (Field $field) {
            if ($field instanceof PivotField) {
                return true;
            }
            return false;
        });
    }

    /**
     * @return array<RelatedField|IntegerField>
     */
    public function getCompositionFields(): array
    {
        return array_filter($this->getFields(), function ($field) {
            if ($field instanceof RelatedField || ($field instanceof IntegerField && $field->isForeignKey())) {
                return $field->hasCompositionContent();
            }
            return false;
        });
    }

    public function getCompositionField(string $fieldName): null|RelatedField
    {
        $field = $this->getField($fieldName);
        if (!$field instanceof RelatedField && !($field instanceof IntegerField && $field->isForeignKey())) return null;
        if (!$field->hasCompositionContent()) return null;
        return $field;
    }

    public function getCompositionValueFields(string $fieldName): array
    {
        $field = $this->getField($fieldName);

        if (!$field instanceof RelatedField && !($field instanceof IntegerField && $field->isForeignKey())) return [];
        if (!$field->hasCompositionContent()) return [];

        return $this->parseCompositionValueFields($field);
    }

    public function getAllCompositionValueFields(): array
    {
        $r = [];
        foreach ($this->getCompositionFields() as $field) {
            if (!$field instanceof RelatedField && !($field instanceof IntegerField && $field->isForeignKey())) continue;
            if (!$field->hasCompositionContent()) continue;

            $r = [...$r, $this->parseCompositionValueFields($field)];
        }

        return $r;
    }

    private function parseCompositionValueFields(IntegerField|RelatedField $field): array
    {
        $r = [];
        foreach ($field->getCompositionValues() as $paramName => $compositionValue) {
            $compositionType = $compositionValue[1];
            if ($compositionType === ComposedValueFeedType::ExtractValue) {
                $r[$paramName] = [$this->getField($compositionValue[0]), $compositionValue[1]];
            } else {
                $r[$paramName] = $compositionValue;
            }
        }
        return $r;
    }

    public function getFieldComposedFields(Field $field): array
    {
        if (!$field instanceof RelatedField && !($field instanceof IntegerField && $field->isForeignKey())) {
            return [];
        }

        $r = [];

        $schema = Schema::get($field->getComponent());

        foreach ($field->getCompositionContent() as $fieldName => $composedFieldName) {
            $composedField = $schema?->getField($composedFieldName);
            if (!$composedField) {

                $nestedCompositionField = $schema->getCompositionFieldComposingThisField($composedFieldName);
                $nestedComposedSchema = Schema::get($nestedCompositionField->getComponent());
                $composedField = $nestedComposedSchema->getField($composedFieldName);
            }

            if ($composedField) {
                $f = clone $composedField;
                $f->setName($fieldName);
                $r[$fieldName] = $f;
            }
        }
        return $r;
    }

    public function getComposedFields(): array
    {
        $r = [];
        foreach ($this->getCompositionFields() as $compositionField) {
            foreach ($this->getFieldComposedFields($compositionField) as $k => $f) {
                $r[$k] = $f;
            }
        }
        return $r;
    }

    public function getComposedField(string $fieldName): null|Field
    {
        $r = array_filter($this->getComposedFields(), function ($field) use ($fieldName) {
            return $field?->getName() === $fieldName;
        });
        $r = reset($r);
        return $r === false ? null : $r;
    }

    public function isComposedField(string $fieldName): bool
    {
        return is_object($this->getComposedField($fieldName));
    }

    public function getCompositionFieldComposingThisField(string $fieldName): null|RelatedField|IntegerField
    {
        foreach ($this->getCompositionFields() as $compositionField) {
            $compositionContent = $compositionField->getCompositionContent();
            if (is_array($compositionContent)) {

                $foreignIdMatcher = "{$fieldName}Id";
                if (substr($fieldName, -2) === 'Id') {
                    $foreignIdMatcher = substr($fieldName, 0, strlen($fieldName) - 2);
                }

                if (in_array($fieldName, $compositionContent) || in_array($foreignIdMatcher, $compositionContent)) {
                    return $compositionField;
                }
                if (array_key_exists($fieldName, $compositionContent) || array_key_exists($foreignIdMatcher, $compositionContent)) {
                    return $compositionField;
                }
            }
        }

        return null;
    }

    /**
     * @return Field[]
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getIdentifiers(): array
    {
        if (count($this->idFields) > 0) return $this->idFields;

        /** @var Field[] $stack */
        $stack = $this->getAllFields();

        $fields = array_filter($stack, function (Field $field) {
            return $field->isIdentifier();
        });

        $this->idColumns = array_values(array_map(function (Field $field) {
            $r = $field->getName();
            // @todo maybe this should be removed
            if ($field instanceof IntegerField && $field->isForeignKey()) $r .= 'Id';
            return $r;
        }, $fields));
        $this->idFields = array_values($fields);
        $this->idColumnsInTable = array_map(function ($field) {
            return $field->getColumn();
        }, $fields);
        return $this->idFields;
    }

    public function hasManyIdentifiers(): bool
    {
        return count($this->getIdentifiers()) > 1;
    }

    public function getIdentifier(string $name): null|Field
    {
        $haystack = $this->getIdentifiers();
        foreach ($haystack as $field) {
            if ($field->getName() === $name) return $field;
        }

        return null;
    }

    public function getIdentifiersNames(): array
    {
        return array_map(function (Field $field) {
            return $field->getName();
        }, $this->getIdentifiers());
    }

    /**
     * @return string
     * @throws InvalidComponentException
     */
    public function getIdString(): string
    {
        $this->getIdentifiers();
        return trim(implode('-', $this->idColumns));
    }

    /**
     * @return string
     * @throws InvalidComponentException
     */
    public function getIdInTableString(): string
    {
        $this->getIdentifiers();
        return trim(implode('-', $this->idColumnsInTable));
    }

    /**
     * @return array|mixed
     * @throws InvalidComponentException
     * @deprecated
     * Avoid using this method.
     * Replaced by
     *  - getIdentifiers (object oriented)
     *  - getIdentifiersNames (strings)
     */
    public function getIdColumn()
    {
        $this->getIdentifiers();
        return $this->idColumns;
    }

    /**
     * @return string
     */
    public function getComponent(): string
    {
        return $this->component;
    }

    /**
     * @param string $component
     * @return array
     * @throws InvalidComponentException|SchemaNotDefinedException
     */
    public function getFieldsPointingToComponent(string $component): array
    {
        /** @var Field[] $fields */
        $fields = $this->getRelationalFields();
        return array_filter($fields, function ($field) use ($component) {
            if (($field instanceof IntegerField && $field->isForeignKey())
                || $field instanceof ForeignKeysField
                || $field instanceof RelatedKeysField
                || $field instanceof PivotField
                || $field instanceof RelatedField) {
                return $field->getComponent() === $component;
            }
            return false;
        });
    }

    /**
     * @param string $component
     * @return Field|null
     * @throws InvalidComponentException|SchemaNotDefinedException
     */
    public function getOneFieldPointingToComponent(string $component, Schema|null $pivotSchema = null): Field|null
    {
        $r = $this->getFieldsPointingToComponent($component);
        if (count($r) > 0) {
            return getArrayFirstPosition($r);
        }

        if ($pivotSchema) {
            $schema = Schema::get($component);
            $instanceSettings = $schema->getInstanceSettings();
            $extendedClass = $instanceSettings->getClassToBeExtended();
            if ($extendedClass) {
                try {
                    $helperInstance = $extendedClass::getInstance();
                    $ownComponent = $helperInstance->getSchema()->getComponent();
                    return $pivotSchema->getOneFieldPointingToComponent($ownComponent);
                } catch (\Exception $e) {

                }
            }
        }
        return null;
    }

    public function getOnePositionField(): Field|null
    {
        /** @var Field[] $fields */
        $fields = $this->getFields();
        $r = array_values(array_filter($fields, function ($field) {
            return ($field instanceof IntegerField && $field->isPosition());
        }));

        $r = reset($r);
        return $r;
    }

    /**
     * @param string $component
     * @param bool $matchOne
     * @return array|mixed
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     */
    public function getColumnsPointingToComponent(string $component, bool $matchOne = false)
    {
        /** @var Field[] $fields */
        $fields = $this->getAllFields();
        $results = array_map(function ($item) {
            return $item->getColumn();
        }, array_filter($fields, function ($field) use ($component) {
            if (($field instanceof IntegerField && $field->isForeignKey())
                || $field instanceof ForeignKeysField
                || $field instanceof RelatedKeysField
                || $field instanceof PivotField
                || $field instanceof RelatedField) {
                return $field->getComponent() === $component;
            }
            return false;
        }));

        if ($matchOne) {
            $results = array_values($results);
            if (count($results) > 0) {
                return $results[0];
            }
        }
        return array_values($results);
    }

    /**
     * @return string
     */
    public function getTable(): string|null
    {
        return $this->table;
    }

    /**
     * @param string $connectorName
     * @return $this
     */
    public function setDatabaseConnector(string $connectorName): self
    {
        $this->databaseConnector = $connectorName;
        return $this;
    }

    /**
     * @return string
     */
    public function getDatabaseConnector(): string
    {
        return $this->databaseConnector;
    }

    public function getAccessPolicyFields(string|AccessPolicyUsage $accessPolicy): array
    {
        $accessPolicy = $accessPolicy instanceof AccessPolicyUsage ? $this->getAccessPolicy($accessPolicy->name) : $this->getAccessPolicy($accessPolicy);

        $r = [];
        foreach ($accessPolicy->availableFields as $key => $val) {
            $searchKey = is_numeric($key) ? $val : $key;
            $f = $accessPolicy->getSchemaField($this, $searchKey);
            if (!$f) $f = $accessPolicy->getSchemaCompositionField($this, $searchKey);

            if ($f) {
                $r[$val] = $f;
            }
        }

        return $r;
    }

    /**
     * @param string|AccessPolicyUsage $accessPolicy
     * @return Field[]
     * @throws InvalidComponentException
     * @throws SchemaNotDefinedException
     * @throws UndefinedAccessPolicyException
     */
    public function getAccessPolicyExcludedFields(string|AccessPolicyUsage $accessPolicy): array
    {
        $accessPolicy = $accessPolicy instanceof AccessPolicyUsage ? $this->getAccessPolicy($accessPolicy->name) : $this->getAccessPolicy($accessPolicy);

        return array_filter($this->getAllFields(), function (Field $field) use ($accessPolicy) {
            return !$accessPolicy->includesFieldName($field->getName());
        });
    }

    /**
     * @param string|AccessPolicyUsage $accessPolicy
     * @return Field[]
     * @throws UndefinedAccessPolicyException
     */
    public function getAccessPolicyComposedFields(string|AccessPolicyUsage $accessPolicy): array
    {
        $accessPolicy = $accessPolicy instanceof AccessPolicyUsage ? $this->getAccessPolicy($accessPolicy->name) : $this->getAccessPolicy($accessPolicy);

        $r = [];
        foreach ($this->getComposedFields() as $key => $field) {
            $included = false;
            if ($accessPolicy->includesCompositionField($field, $key)) {
                $included = true;
            }

            if ($included) {
                /** @var Field $f */
                $f = clone $field;
                $f->setName($key);
                $r[$key] = $f;
            }
        }
        return $r;
    }

    /**
     * @param string $value
     * @param string $label
     * @param array $additionalFields
     * @return $this
     * @deprecated
     */
    public function setFieldsForRelatedMode(string $value, string $label, array $additionalFields = []): static
    {
        $this->setRelatedAccessPolicy([$value => 'value', $label => 'label', ...$additionalFields]);
        return $this;
    }

    public function register(): static
    {
        static::$stack[$this->getComponent()] = $this;
        return $this;
    }

    public function getItemInstance($id = null)
    {
        return Instantiator::make($this->getComponent(), $id);
    }

    public function getOne(Query|null $query = null): Item|null
    {
        if (!$query) $query = $this->getQueryBuilder();
        if (!$query) $query = $this->getQueryBuilder();
        $query->pagination(1, 1);
        $r = Instantiator::makeResults($this->getComponent(), $query->selectDistinct());
        if (count($r) > 0) {
            return $r[0];
        }
        return null;
    }

    public function getOneRaw(Query|null $query = null): array|null
    {
        if (!$query) $query = $this->getQueryBuilder();
        if (!$query) $query = $this->getQueryBuilder();
        $query->pagination(1, 1);
        $r = $query->selectDistinct();
        if (count($r) > 0) {
            return $r[0];
        }
        return null;
    }

    public function getMany(Query|null $query = null)
    {
        if (!$query) $query = $this->getQueryBuilder();
        return Instantiator::makeResults($this->getComponent(), $query->selectDistinct());
    }

    public function getManyRaw(Query|null $query = null): array
    {
        if (!$query) $query = $this->getQueryBuilder();
        return $query->selectDistinct();
    }

    public function getPage(Query|null $query = null, int|null $page = null, int|null $itemsPerPage = null)
    {
        if (!$query) $query = $this->getQueryBuilder();
        $limit = $itemsPerPage;
        if ($limit <= 0) $limit = $query->getLimit();
        if ($limit <= 0) $limit = $this->getItemsPerPage();
        if ($limit >= 0) $query->pagination($page, $limit);
        return Instantiator::makeResults($this->getComponent(), $query->selectDistinct());
    }

    public function getPageRaw(Query|null $query = null, int|null $page = null, int|null $itemsPerPage = null)
    {
        if (!$query) $query = $this->getQueryBuilder();
        $limit = $itemsPerPage;
        if ($limit <= 0) $limit = $query->getLimit();
        if ($limit <= 0) $limit = $this->getItemsPerPage();
        if ($limit >= 0) $query->pagination($page, $limit);
        return $query->selectDistinct();
    }

    public function getAmountOfPages(Query|null $query = null, string|null $countableField = null, int|null $itemsPerPage = null): int
    {
        $total = $this->getAmountOfItems($query, $countableField);
        if ($total === 0) return 0;
        if ($itemsPerPage <= 0) $itemsPerPage = $this->getItemsPerPage();
        if ($itemsPerPage <= 0) return 0;
        return getTotalPages($total, $itemsPerPage);
    }

    public function getAmountOfItems(Query|null $query = null, string|null $countableField = null, int|null $itemsPerPage = null): int
    {
        if (!$query) $query = $this->getQueryBuilder();
        if (!$countableField) $countableField = $this->getCountableField();
        if (!$countableField) return 0;

        return $query->count($countableField);
    }

    #[Experimental(since: "0.2.10", message:"Access policy filter it's experimental. Use it at your own risk")]
    public function getQueryBuilder(string $accessPolicy = ''): Query
    {
        $policy = null;
        if ($accessPolicy) $policy = $this->getAccessPolicy($accessPolicy);

        return QueryBuilderHelper::getComponentQuery($this->getComponent(), $policy);
    }

    public function getWhereBuilder(): Where
    {
        return Instantiator::getCustomWhere($this->getComponent());
    }

    public function setSlugPattern(string $pattern): static
    {
        $this->slugPattern = $pattern;
        return $this;
    }

    public function getSlugPattern(): string
    {
        return $this->slugPattern;
    }

    public function addWebItemActionHookHandler(WebItemActionHookHandler $handler): static
    {
        $this->webItemActionHookHandlers[] = $handler;
        return $this;
    }

    /**
     * @param WebItemAction $action
     * @param WebItemActionHook $hook
     * @return WebItemActionHookHandler[]
     */
    protected function getWebItemActionHookHandlers(WebItemAction $action, WebItemActionHook $hook): array
    {
        return array_filter($this->webItemActionHookHandlers, function (WebItemActionHookHandler $handler) use ($action, $hook) {
            return $handler->action === $action && $handler->hook === $hook;
        });
    }

    public function runWebItemActionHookHandlers(WebItemAction $action, WebItemActionHook $hook, array $handlerArgs, array|null $customHooks = null): Response|null
    {
        $hooks = is_null($customHooks) ? $this->getWebItemActionHookHandlers($action, $hook) : $customHooks;
        foreach ($hooks as $hook) {
            $args = $handlerArgs;

//            // @todo replace with runCallable function
//
//            $reflectionMethod = new \ReflectionMethod($hook->handler[0], $hook->handler[1]);
//
//            $params = $reflectionMethod->getParameters();
//
//            $paramsKeys = array_map(function (\ReflectionParameter $param) {
//                return $param->getName();
//            }, $params);
//
//            foreach (array_keys($args) as $key) {
//                if (!in_array($key, $paramsKeys)) unset($args[$key]);
//            }
//
//            $hookResponse = call_user_func_array($hook->handler, $args);
            $hookResponse = runCallable($hook->handler, $args);

            if ($hookResponse) {

                if ($hookResponse instanceof Response) {
                    return $hookResponse;
                }

//                if (is_numeric($hookResponse)) $hookResponse = HttpStatus::tryFrom($hookResponse);
//                if ($hookResponse instanceof HttpStatus) {
//                    return new Response($hookResponse->value);
//                }
            }
        }
        return null;
    }

    public function getInstanceCode(array|Item $instanceData, string|int|array|null $instanceId = null): string
    {
        if (is_array($instanceId)) $instanceId = implode('-', $instanceId);

        if (!$instanceId) {

            if ($instanceData instanceof Item) {
                $instanceData = $instanceData->autoRead();
            }

            $relatedIdentifiers = $this->getIdentifiers();

            $instanceCode = [];
            foreach ($relatedIdentifiers as $identifier) {
                $instanceCode[] = $instanceData[$identifier->getName()];
            }

            $instanceId = implode('-', $instanceCode);
        }

        return "{$this->getComponent()}_{$instanceId}";
    }

    public function decodeInstanceCode(string $code): null|array
    {
        $component = $this->component;
        if (!str_starts_with($code, "{$component}_")) return null;

        $l = strlen("{$component}_");
        $code = substr($code, $l);
        $data = explode('-', $code);

        $relatedIdentifiers = array_values($this->getIdentifiers());

        $r = [];
        foreach ($relatedIdentifiers as $i => $identifier) {
            $r[$identifier->getName()] = $data[$i];
        }
        return $r;
    }


    public function filterBuilder(Query &$builder, array $data): void
    {
        $langCode = Locale::getLangCode();

        foreach ($data as $fieldName => $value) {

            $mode = null;

            if (str_contains($fieldName, ':')) {
                $aux = explode(':', $fieldName);
                $mode = FieldFilterMode::tryFrom($aux[0]);
                $fieldName = $aux[1];
            }

            $field = $this->getField($fieldName);
            if (!$field) continue;

            if ($field instanceof StringField) {
                $v = is_string($value) ? clearInput($value) : $value;
                if ($v) {
                    if ($field->isI18nJson()) {
                        if (is_array($value)) {
                            $v = $value[$langCode];
                            $builder->andStringLike($field->getLocaleColumn($langCode), $v);
                        } else {
                            $builder->andStringLike($field->getLocaleColumn($langCode), $value);
                        }

                    } else {
                        $builder->andStringLike($field->getColumn(), $v);
                    }
                }

            } else if ($field instanceof IntegerField) {
                if (is_array($value)) {
                    if (count($value) > 0) $builder->andIntegerIn($field->getColumn(), $value);

                } else {
                    $builder->andIntegerEqual($field->getColumn(), (int)$value);
                }

            } else if ($field instanceof JSONField) {
                if ($field->isI18nJson()) {
                    if (is_string($value)) {
                        $langCode = Locale::getLangCode();
                        $builder->andStringEqual($field->getLocaleColumn($langCode), $value);
                    }
                }

            } else if ($field instanceof DateTimeField) {
                $col = $field->getColumn();
                switch ($mode) {
                    case FieldFilterMode::greaterOrEqualThan:
                        $builder->andDatetimeGreaterOrEqualThan($col, $value);
                        break;

                    case FieldFilterMode::greaterThan:
                        $builder->andDatetimeGreaterThan($col, $value);
                        break;

                    case FieldFilterMode::lowerOrEqualThan:
                        $builder->andDatetimeLowerOrEqualThan($col, $value);
                        break;

                    case FieldFilterMode::lowerThan:
                        $builder->andDatetimeLowerThan($col, $value);
                        break;

                    case FieldFilterMode::notEqual:
                        $builder->andDatetimeNot($col, $value);
                        break;

                    case FieldFilterMode::notLike:
                        $builder->andDatetimeNotLike($col, $value);
                        break;

                    case FieldFilterMode::notBeginsLike:
                        $builder->andDatetimeNotBeginsLike($col, $value);
                        break;

                    case FieldFilterMode::notEndsLike:
                        $builder->andDatetimeNotEndsLike($col, $value);
                        break;

                    default:
                        $builder->andDatetimeEqual($col, $value);
                        break;
                }
            }
        }
    }

    public function filterBuilderWithUniqueData(Query &$builder, array $data): void
    {
        $fields = $this->getUniqueFields();
        if (count($fields) === 0) return;

        // Filter data and keep only unique fields info
        $payload = [];
        foreach ($fields as $field) {
            $k = $field->getName();

            if (array_key_exists($k, $data)) {
                $payload[$k] = $data[$k];
            }
        }

        if (count($payload) === 0) return;
        $this->filterBuilder($builder, $payload);
    }

    protected ItemToI18nPolicy|null $itemToI18nPolicy = null;

    public function setItemToI18nPolicy(string $i18nKey, string $valueField, string $labelField, callable|null $queryBuilderTweak = null): static
    {
        $this->itemToI18nPolicy = new ItemToI18nPolicy($i18nKey, $valueField, $labelField, $queryBuilderTweak);
        return $this;
    }

    public function hasItemToI18nPolicy(): bool
    {
        return $this->itemToI18nPolicy instanceof ItemToI18nPolicy;
    }

    public function getItemToI18nPolicy(): ?ItemToI18nPolicy
    {
        return $this->itemToI18nPolicy;
    }

    public static function getSchemasWithItemToI18nPolicy()
    {
        return array_filter(static::$stack, function (Schema $schema) {
            return $schema->hasItemToI18nPolicy();
        });
    }

    public function applyIdentifierConstraintsToQueryFromInstance(Query $query, Item $instance): static
    {
        /** @var Field[] $fields */
        $fields = $this->getIdentifiers();

        foreach ($fields as $field) {
            $prop = $field->getName();
            if ($field instanceof IntegerField) {
                $query->andIntegerEqual($field->getColumn(), $instance->retrieveValue($prop, [], RetrieveDataMode::Raw));

            } elseif ($field instanceof StringField) {
                $query->andStringEqual($field->getColumn(), $instance->retrieveValue($prop, [], RetrieveDataMode::Raw));

            } elseif ($field instanceof DateTimeField) {
                $query->andDatetimeEqual($field->getColumn(), $instance->retrieveValue($prop, [], RetrieveDataMode::Raw));
            }
        }

        return $this;
    }

    public function applyIdentifierConstraintsToQueryFromData(Query $query, array|int|string $data): static
    {
        /** @var Field[] $fields */
        $fields = $this->getIdentifiers();

        if (!is_array($data)) {
            if (count($fields) === 1) {
                $data = [$fields[0]->getName() => $data];
            } else {
                return $this;
            }
        }

        foreach ($fields as $field) {
            if ($field instanceof IntegerField) {
                $query->andIntegerEqual($field->getColumn(), $data[$field->getName()]);

            } elseif ($field instanceof StringField) {
                $query->andStringEqual($field->getColumn(), $data[$field->getName()]);

            } elseif ($field instanceof DateTimeField) {
                $query->andDatetimeEqual($field->getColumn(), $data[$field->getName()]);
            }
        }

        return $this;
    }

    public function getBatchActions(array $items): BatchActions
    {
        return BatchActions::fromComponent($this->getComponent(), $items);
    }

    public function getDynamicDataSource(DynamicDataSourcePayload $payload): static
    {
        $component = "{$this->component}_{$payload->table}";
        if (Schema::exists($component)) return Schema::get($component);

        $r = clone $this;
        $r->table = $payload->table;
        $r->component = $component;
        $r->context = SchemaContext::DynamicDataSourcePointer;

        $keys = array_filter($payload->fields, function ($key) {
            return !str_contains($key, ' as ');
        });
        $fields = $this->getFields();
        $finalFields = array_map(function ($k) use ($fields) { return $fields[$k]; }, $keys);

        $r->setFields($finalFields);
        Schema::add($r);
        return $r;
    }

    public static function fromContractSerializedConfig(string $config): static|null
    {
        $decoded = json_decode($config, true);
        if (!$decoded['component']) return null;

        $table = $decoded['table'] ?? '';

        $r = new static($table, $decoded['component']);

        foreach ($decoded['fields'] as $field) {
            $f = null;
            switch ($field['type']) {
                case 'int':
                    if (isset($decoded['foreignKey'])) {
                        $f = IntegerField::foreignKey($field['foreignKey']['component'], $field['name'], $field['column']);
                    } else {
                        $f = IntegerField::define($field['name'], $field['column']);
                    }
                    break;

                case 'float':
                    $f = FloatField::define($field['name'], $field['column']);
                    break;

                case 'boolean':
                    $f = BooleanField::define($field['name'], $field['column']);
                    break;

                case 'text':
                    $f = StringField::define($field['name'], $field['column']);
                    break;

                case 'email':
                    $f = StringField::email($field['name'], $field['column']);
                    break;

                case 'password':
                    $f = StringField::sha256Hash($field['secureSeed'], $field['name'], $field['column']);
                    break;

                case 'concat':
                    $f = StringField::concat($field['name'], $field['fields'], $field['separator']);
                    break;

                case 'json':
                    if ($field['associative']) {
                        $f = JSONField::associative($field['name'], $field['column']);
                    } else {
                        $f = JSONField::define($field['name'], $field['column']);
                    }

                    if ($field['translations']) {
                        $f->setIsI18nJson();
                    }
                    break;

                case 'pivot':
                    $relation = $field['relation'];
                    $f = PivotField::definePivot($relation['component'], $relation['table'], $field['name'], $field['column'], $relation['pivotComponent']);

                    $pivotFields = [];
                    foreach ($relation['fields'] as $pivotField) {
                        switch ($pivotField['type']) {
                            case 'int':
                                if ($pivotField['foreignKey']) {
                                    $targetComponent = $pivotField['foreignKey']['component'];
                                    if ($targetComponent === $decoded['component']) {
                                        $pivotFields[] = IntegerField::leftPivot($pivotField['foreignKey']['component'], $pivotField['name'], $pivotField['column'] ?? '');
                                    } else {
                                        $pivotFields[] = IntegerField::rightPivot($pivotField['foreignKey']['component'], $pivotField['name'], $pivotField['column'] ?? '');
                                    }
                                } else {
                                    $pivotFields[] = IntegerField::position($pivotField['name'], $pivotField['column'] ?? '');
                                }
                                break;
                        }
                    }

                    $f->setFields($pivotFields);
                    break;

            }

            if ($f) {
                if (isset($field['identifier']) && (bool)$field['identifier'] === true) {
                    $f->setIsIdentifier(true);
                }

                $r->addField($f);
            }
        }

        foreach ($decoded['accessPolicies'] as $accessPolicy => $content) {
            $r->addAccessPolicy($accessPolicy, $content);
        }

        return $r;
    }
}