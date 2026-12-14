<?php

namespace AssetSyncAgent;

use AssetSyncFields;
use CommonDBTM;
use DBmysql;
use Glpi\Asset\Asset;
use Throwable;

require_once __DIR__ . '/SyncException.php';
require_once __DIR__ . '/Notes.php';
require_once __DIR__ . '/Values.php';
require_once __DIR__ . '/History.php';
require_once __DIR__ . '/Fields.php';
require_once __DIR__ . '/Changes.php';

final class Sync
{
    public static function handle(array $request): array
    {
        global $CFG_GLPI, $DB;

        $type = $request['itemtype'] ?? null;
        $entity = $request['entity_id'] ?? null;
        $serial = $request['serial'] ?? null;
        $operation = $request['operation'] ?? null;
        if (!is_string($type) || !is_int($entity) || $entity < 0
            || !in_array($operation, ['probe', 'apply', 'changes'], true)
            || ($operation !== 'changes' && (!is_string($serial) || trim($serial) === ''
                || mb_strlen($serial) > 255 || str_contains($serial, "\0"))))
        {
            throw new SyncException('invalid_request');
        }
        if (!in_array($type, $CFG_GLPI['asset_types'] ?? [], true) || !is_subclass_of($type, CommonDBTM::class))
        {
            throw new SyncException('asset_type_unavailable', 422);
        }

        $table = $type::getTable();
        $columns = $DB->listFields($table);
        if (!isset($columns['id'], $columns['serial'], $columns['entities_id']) || !$type::canView())
        {
            throw new SyncException('asset_type_unavailable', 403);
        }

        // The custom asset classes share a table. Their definition ID is part of the identity.
        $scope = ['entities_id' => $entity];
        foreach (['is_deleted', 'is_template'] as $column)
        {
            if (isset($columns[$column]))
            {
                $scope[$column] = 0;
            }
        }
        if (is_subclass_of($type, Asset::class) && isset($columns['assets_assetdefinitions_id']))
        {
            $scope['assets_assetdefinitions_id'] = (int) $type::getDefinition()->getID();
        }
        $asset = new $type();
        if ($operation === 'changes')
        {
            $cursor = $request['cursor'] ?? null;
            if (!array_key_exists('cursor', $request) || ($cursor !== null && (!is_int($cursor) || $cursor < 0)))
            {
                throw new SyncException('invalid_request');
            }
            return Changes::read($asset, $scope, $cursor, self::getList($request, 'fields'));
        }

        $serial = trim($serial);
        $conditions = ["TRIM(serial) = '" . $DB->escape($serial) . "'"];
        foreach ($scope as $column => $value)
        {
            $conditions[] = DBmysql::quoteName($column) . ' = ' . $value;
        }
        $lookup = 'SELECT id FROM ' . DBmysql::quoteName($table) . ' WHERE ' . implode(' AND ', $conditions) . ' LIMIT 2';

        if ($operation === 'probe')
        {
            return self::transaction(static fn() => self::probe($asset, $entity, $lookup, $request));
        }

        // Use the scope as the lock key so equivalent serials under the DB collation share a lock.
        // The short, nonblocking lock also covers the gap before an asset exists.
        $lock = hash('sha256', 'assetsyncagent:' . $DB->dbdefault . ':' . $type . ':' . $entity);
        $result = $DB->doQuery("SELECT GET_LOCK('$lock', 0)");
        if ((int) $DB->result($result, 0, 0) !== 1)
        {
            throw new SyncException('asset_busy', 409);
        }
        try
        {
            // Take row locks without locking unrelated serial ranges or using stale snapshots.
            $DB->doQuery('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            return self::transaction(static fn() => self::apply($asset, $entity, $serial, $lookup, $request));
        }
        finally
        {
            $DB->doQuery("SELECT RELEASE_LOCK('$lock')");
        }
    }

    private static function transaction(callable $work): array
    {
        global $DB;
        $DB->beginTransaction();
        try
        {
            $result = $work();
            $DB->commit();
            return $result;
        }
        catch (Throwable $error)
        {
            $DB->rollBack();
            if ($error instanceof \mysqli_sql_exception && in_array($error->getCode(), [1205, 1213], true))
            {
                throw new SyncException('asset_busy', 409);
            }
            throw $error;
        }
    }

    private static function findId(string $lookup, bool $lock = false): ?int
    {
        global $DB;
        $rows = $DB->doQuery($lookup . ($lock ? ' FOR UPDATE' : ''));
        $row = $DB->fetchAssoc($rows);
        if ($row !== null && $DB->fetchAssoc($rows) !== null)
        {
            throw new SyncException('ambiguous_serial', 409);
        }
        return $row === null ? null : (int) $row['id'];
    }

    private static function probe(CommonDBTM $asset, int $entity, string $lookup, array $request): array
    {
        $descriptors = self::getList($request, 'fields');
        $allowUnresolvedDropdown = ($request['include_unresolved_dropdowns'] ?? false) === true;
        $allowUnresolvedBoolean = ($request['include_unresolved_booleans'] ?? false) === true;
        $numericBooleans = ($request['boolean_values_as_integers'] ?? false) === true;
        $id = self::findId($lookup);
        if ($id === null)
        {
            $asset->getEmpty();
            $asset->fields['entities_id'] = $entity;
        }
        else
        {
            self::loadForRead($asset, $id);
        }

        $fields = new AssetSyncFields($asset, $entity);
        $values = [];
        foreach ($descriptors as $descriptor)
        {
            if (!is_array($descriptor))
            {
                throw new SyncException('field_unavailable', 422);
            }
            $field = $fields->resolve($descriptor);
            if ($id !== null)
            {
                $snapshot = $fields->read($field, $allowUnresolvedDropdown, $allowUnresolvedBoolean);
                // Older Controllers still expect booleans. Convert only the requested wire format.
                if ($numericBooleans && $snapshot['kind'] === 'boolean' && is_bool($snapshot['value']))
                {
                    $snapshot['value'] = (int) $snapshot['value'];
                }
                $values[$descriptor['id']] = $snapshot;
            }
        }
        if ($id === null)
        {
            return ['ok' => true, 'exists' => false];
        }
        return ['ok' => true, 'exists' => true, 'asset_id' => $id, 'values' => (object) $values];
    }

    private static function apply(CommonDBTM $asset, int $entity, string $serial, string $lookup, array $request): array
    {
        $create = $request['create'] ?? null;
        $numericBooleans = ($request['boolean_values_as_integers'] ?? false) === true;
        $expectedId = $request['expected_asset_id'] ?? null;
        $nativeSeeds = $request['initial_native'] ?? null;
        $mappedEntries = self::getList($request, 'values');
        $expectedEntries = self::getList($request, 'expected');
        $initialEntries = self::getList($request, 'initial');
        if (!is_bool($create) || !array_key_exists('expected_asset_id', $request) || !is_array($nativeSeeds)
            || ($nativeSeeds !== [] && array_is_list($nativeSeeds))
            || ($create ? ($expectedId !== null || $expectedEntries !== []) : (!is_int($expectedId) || $expectedId <= 0)))
        {
            throw new SyncException('invalid_request');
        }

        $id = self::findId($lookup, true);
        if ($create && $id !== null)
        {
            throw new SyncException('asset_changed', 409);
        }
        if (!$create && $id !== $expectedId)
        {
            throw new SyncException('asset_identity_changed', 409);
        }

        if ($create)
        {
            $identity = ['entities_id' => $entity, 'serial' => $serial];
            $asset->getEmpty();
            if (!$asset->can(-1, CREATE, $identity))
            {
                throw new SyncException('asset_access_denied', 403);
            }
        }
        else
        {
            self::loadForRead($asset, $id);
            if ($mappedEntries !== [] && !$asset->can($id, UPDATE))
            {
                throw new SyncException('asset_access_denied', 403);
            }
        }

        $before = $create ? [] : $asset->fields;
        $fields = new AssetSyncFields($asset, $entity);
        $mapped = self::resolveEntries($fields, $mappedEntries, true, $create ? $serial : null);
        $expected = self::resolveEntries($fields, $expectedEntries, false, numericBooleans: $numericBooleans);
        $seeds = [];
        if ($create)
        {
            $seeds = self::resolveEntries($fields, $initialEntries, true);
            foreach ($nativeSeeds as $column => $value)
            {
                if (!is_string($column) || ($value !== null && !is_scalar($value)))
                {
                    throw (new SyncException('invalid_field_value', 422))
                        ->because('Native asset fields must be submitted by column name with a single value per column.');
                }
                if ($value === null || $value === '')
                {
                    continue;
                }
                // The source may have columns the destination model does not expose for portable writes.
                $field = $fields->resolveNativeColumn($column);
                if ($field !== null)
                {
                    $seeds[$field['key']] ??= ['field' => $field, 'value' => $value];
                }
            }
        }
        elseif (array_diff_key($mapped, $expected) !== [])
        {
            // An update without an expectation for every written field cannot be replayed safely.
            throw new SyncException('invalid_request');
        }

        $writes = $mapped + $seeds;
        if (!$create)
        {
            $fields->lockContainers(array_column($writes + $expected, 'field'));
            foreach ($expected as $key => $entry)
            {
                $expectedValue = $entry['value'];
                $expectsUnresolvedDropdown = Values::isUnresolvedDropdown($expectedValue);
                $expectsUnresolvedBoolean = Values::isUnresolvedBoolean($expectedValue);
                if ($expectsUnresolvedDropdown)
                {
                    $replacement = $writes[$key]['value'] ?? null;
                    if ($entry['field']['kind'] !== 'dropdown' || !is_string($replacement) || trim($replacement) === '')
                    {
                        throw (new SyncException('invalid_field_value', 422))->forField($entry['field'])
                            ->because('An unavailable dropdown option requires a non-empty replacement label.');
                    }
                }
                if ($expectsUnresolvedBoolean)
                {
                    $replacement = $writes[$key]['value'] ?? null;
                    if ($entry['field']['source'] !== 'fields' || $entry['field']['kind'] !== 'boolean'
                        || ($replacement !== 0 && $replacement !== 1))
                    {
                        throw (new SyncException('invalid_field_value', 422))->forField($entry['field'])
                            ->because('An invalid stored Yes/No value requires an explicit replacement of 0 or 1.');
                    }
                }

                // Recheck the exact stored value under the same lock as the replacement.
                $currentValue = $fields->read($entry['field'], $expectsUnresolvedDropdown, $expectsUnresolvedBoolean)['value'];
                if ($currentValue !== $expectedValue)
                {
                    throw new SyncException('asset_changed', 409);
                }
            }
        }

        $native = [];
        $nativeFields = [];
        $containers = [];
        $notes = [];
        $notesField = null;
        $planned = [];
        foreach ($writes as $key => $entry)
        {
            $field = $entry['field'];
            $planned[$key] = $fields->plan($field, $entry['value'], $native, $containers, $notes);
            if ($field['source'] === 'native' || $field['source'] === 'custom')
            {
                $nativeFields[] = $field;
            }
            elseif ($field['source'] === 'notes')
            {
                $notesField = $field;
            }
        }

        // Record sync history below, where a failed audit write can roll back the apply.
        // The native GLPI model reports one result for all submitted columns.
        if ($create)
        {
            $id = $asset->add(['entities_id' => $entity, 'serial' => $serial, '_skip_rules' => true] + $native, [], false);
            if (!$id)
            {
                throw (new SyncException('invalid_field_value', 422))->forGroup('Native asset fields', $nativeFields)
                    ->because('GLPI B declined to create the asset using the submitted native fields.');
            }
            $id = (int) $id;
        }
        elseif ($native !== [] && !$asset->update(['id' => $id, '_skip_rules' => true] + $native, false))
        {
            throw (new SyncException('invalid_field_value', 422))->forGroup('Native asset fields', $nativeFields)
                ->because('GLPI B declined to update the asset using the submitted native fields.');
        }

        $storedSerial = $create ? $serial : $before['serial'];
        if (self::findId($lookup, true) !== $id || !$asset->getFromDB($id)
            || (int) $asset->fields['entities_id'] !== $entity || $asset->fields['serial'] !== $storedSerial)
        {
            throw new SyncException('asset_identity_changed', 409);
        }
        $fields->saveContainers($containers);
        if ($notes !== [] && $notesField !== null)
        {
            try
            {
                Notes::addMissing($asset, $notes);
            }
            catch (SyncException $error)
            {
                throw $error->forField($notesField)->because('GLPI B could not add a note to this asset.');
            }
        }

        if (!$create)
        {
            self::checkUnmappedFields($asset, $before, $native);
        }

        if ($create)
        {
            $fields->recordCreation();
        }

        $hasFieldChanges = false;
        $appliedValues = [];
        // Some GLPI models silently ignore or normalize inputs. Check the actual stored values.
        foreach ($writes as $key => $entry)
        {
            $storedValue = $fields->read($entry['field'])['value'];
            if ($storedValue !== $planned[$key])
            {
                throw (new SyncException('invalid_field_value', 422))->forField($entry['field'])
                    ->because('The value stored by GLPI B differs from the value it was expected to save.');
            }
            if (isset($mapped[$key]))
            {
                // Report the value verified after saving, using the same wire format as probe.
                $appliedValue = $storedValue;
                if ($numericBooleans && $entry['field']['kind'] === 'boolean' && is_bool($storedValue))
                {
                    $appliedValue = (int) $storedValue;
                }
                $appliedValues[$entry['field']['id']] = $appliedValue;
            }
            $previousValue = $create ? null : $expected[$key]['value'];
            if ($create || $storedValue !== $previousValue)
            {
                $fields->recordEdit($entry['field'], $previousValue, $storedValue, $create);
                $hasFieldChanges = true;
            }
        }

        if (!$create && $hasFieldChanges)
        {
            self::touchAsset($asset);
        }
        return ['ok' => true, 'asset_id' => $id, 'applied_values' => (object) $appliedValues];
    }

    private static function touchAsset(CommonDBTM $asset): void
    {
        $currentTime = $_SESSION['glpi_currenttime'];
        if (!array_key_exists('date_mod', $asset->fields) || $asset->fields['date_mod'] === $currentTime)
        {
            return;
        }

        // Related records such as notes and Fields containers do not update the asset's Last Update.
        $asset->fields['date_mod'] = $currentTime;
        if (!$asset->updateInDB(['date_mod']))
        {
            throw new SyncException('field_write_failed', 500);
        }
    }

    private static function checkUnmappedFields(CommonDBTM $asset, array $before, array $native): void
    {
        $allowed = $native + ['date_mod' => null];
        if ($asset instanceof Asset)
        {
            // Custom asset values are loaded individually as custom_* fields by GLPI.
            $allowed['custom_fields'] = null;
        }
        foreach (array_diff_key($before, $allowed) as $column => $value)
        {
            if ($value !== ($asset->fields[$column] ?? null))
            {
                // A model or asset rule tried to change a field outside this request.
                throw new SyncException('unmapped_field_changed', 409);
            }
        }
    }

    private static function loadForRead(CommonDBTM $asset, int $id): void
    {
        if (!$asset->getFromDB($id))
        {
            throw new SyncException('asset_identity_changed', 409);
        }
        if (!$asset->can($id, READ))
        {
            throw new SyncException('asset_access_denied', 403);
        }
    }

    private static function getList(array $request, string $key): array
    {
        $list = $request[$key] ?? null;
        if (!is_array($list) || !array_is_list($list))
        {
            throw new SyncException('invalid_request');
        }
        return $list;
    }

    private static function resolveEntries(
        AssetSyncFields $fields,
        array $entries,
        bool $write,
        ?string $creationSerial = null,
        bool $numericBooleans = false
    ): array
    {
        $resolved = [];
        foreach ($entries as $entry)
        {
            if (!is_array($entry) || !is_array($entry['field'] ?? null) || !array_key_exists('value', $entry))
            {
                throw new SyncException('invalid_request');
            }
            $field = $fields->resolve($entry['field']);
            if ($creationSerial !== null && $field['source'] === 'native' && $field['column'] === 'serial'
                && is_string($entry['value']) && trim($entry['value']) === $creationSerial)
            {
                // The create identity already supplies this serial. Never write it from a mapping.
                continue;
            }
            if ($write && !$field['writable'])
            {
                throw (new SyncException('field_read_only', 403))->forField($field)
                    ->because('The destination field is read-only for the sync account.');
            }
            if ($write && is_array($entry['value']) && array_key_exists('unresolved_boolean', $entry['value']))
            {
                throw (new SyncException('invalid_field_value', 422))->forField($field)
                    ->because('An unresolved Yes/No marker can only be used to check the existing value.');
            }
            if (isset($resolved[$field['key']]))
            {
                throw new SyncException('invalid_request');
            }
            $value = $entry['value'];
            // Keep Yes/No expectations as booleans for comparison and history.
            if ($numericBooleans && $field['kind'] === 'boolean' && ($value === 0 || $value === 1))
            {
                $value = (bool) $value;
            }
            $resolved[$field['key']] = ['field' => $field, 'value' => $value];
        }
        return $resolved;
    }
}
