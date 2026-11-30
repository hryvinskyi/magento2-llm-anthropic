<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Magento\Config\Model\Config;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Saves settings of the AI section the way the admin form does, and leaves the configuration, its cache and every
 * cache type as they were found.
 *
 * The form posts a section with its groups to the platform's configuration model, which runs each field's
 * backend model with the values of its group. Every row of the section is noted before the test and put back
 * after it, then the configuration is reloaded: the platform rebuilds its cache when it saves, and a cache built
 * from rows the test wrote would outlive the test's own transaction. Cache types the save invalidated are
 * cleaned.
 */
trait SavesSettings
{
    /**
     * @var list<array<string, mixed>>
     */
    private array $sectionRowsBefore = [];

    /**
     * @var list<string>
     */
    private array $invalidatedBefore = [];

    /**
     * Note what the section and the cache types hold now
     *
     * @return void
     */
    private function noteSettings(): void
    {
        $this->sectionRowsBefore = $this->sectionRows();
        $this->invalidatedBefore = array_map(
            'strval',
            array_keys($this->service(TypeListInterface::class)->getInvalidated())
        );
    }

    /**
     * Put the section's rows back, reload the configuration and clean the cache types the test invalidated
     *
     * @return void
     */
    private function restoreSettings(): void
    {
        $connection = $this->database();
        $connection->delete($this->configTable(), ['path LIKE ?' => 'hryvinskyi_llm/%']);
        foreach ($this->sectionRowsBefore as $row) {
            $connection->insert($this->configTable(), $row);
        }
        $this->service(ReinitableConfigInterface::class)->reinit();
        $cacheTypes = $this->service(TypeListInterface::class);
        foreach (array_keys($cacheTypes->getInvalidated()) as $type) {
            if (!in_array((string) $type, $this->invalidatedBefore, true)) {
                $cacheTypes->cleanType((string) $type);
            }
        }
    }

    /**
     * Save groups of the AI section at the default scope, as the settings form posts them
     *
     * @param array<string, array<string, string>> $groups group id => field id => value
     * @return void
     */
    private function saveAsTheForm(array $groups): void
    {
        $posted = [];
        foreach ($groups as $group => $fields) {
            foreach ($fields as $field => $value) {
                $posted[$group]['fields'][$field]['value'] = $value;
            }
        }
        $this->newInstance(Config::class, ['data' => [
            'section' => 'hryvinskyi_llm',
            'website' => null,
            'store' => null,
            'groups' => $posted,
        ]])->save();
    }

    /**
     * Save the rows of a table field of the AI section at the default scope, as the settings form posts them
     *
     * @param string $group
     * @param string $field
     * @param array<string, mixed> $rows row id => column => value, as the form names them
     * @return void
     */
    private function saveRowsAsTheForm(string $group, string $field, array $rows): void
    {
        $this->newInstance(Config::class, ['data' => [
            'section' => 'hryvinskyi_llm',
            'website' => null,
            'store' => null,
            'groups' => [$group => ['fields' => [$field => ['value' => $rows]]]],
        ]])->save();
    }

    /**
     * The value stored at a default-scope path, as it is in the database; null when there is no row
     *
     * @param string $path
     * @return string|null
     */
    private function stored(string $path): ?string
    {
        $connection = $this->database();
        $values = $connection->fetchCol(
            $connection->select()
                ->from($this->configTable(), ['value'])
                ->where('path = ?', $path)
                ->where('scope = ?', 'default')
                ->where('scope_id = ?', 0)
        );
        if ($values === []) {
            return null;
        }
        $value = reset($values);

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Every row of the AI section
     *
     * @return list<array<string, mixed>>
     */
    private function sectionRows(): array
    {
        $connection = $this->database();
        $rows = [];
        $select = $connection->select()->from($this->configTable())->where('path LIKE ?', 'hryvinskyi_llm/%');
        foreach ($connection->fetchAll($select) as $row) {
            if (is_array($row)) {
                $rows[] = array_combine(array_map('strval', array_keys($row)), array_values($row));
            }
        }

        return $rows;
    }

    /**
     * The configuration table
     *
     * @return string
     */
    private function configTable(): string
    {
        return $this->service(ResourceConnection::class)->getTableName('core_config_data');
    }

    /**
     * The default database connection
     *
     * @return AdapterInterface
     */
    private function database(): AdapterInterface
    {
        return $this->service(ResourceConnection::class)->getConnection();
    }
}
