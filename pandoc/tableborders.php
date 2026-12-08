#!/usr/bin/env php
<?php
/**
 * Pandoc filter: marks tables that should have cell borders, or a wider grid, in the Word file.
 *
 * Pandoc's docx writer gives every table the same style and width, and ignores HTML borders.
 * The HTML marks a table that should have borders with the class "table-borders", and one
 * whose columns should fill a wider grid with "table-full-width"; this filter gives each
 * such table an id from docxTableMarkId() that names its changes. Pandoc writes a table's
 * id as a bookmark just before the table, and updateMarkedDocxTables()
 * (docxtableborders.php) then changes the tables after those bookmarks and removes the
 * bookmarks.
 */
error_reporting(E_ALL & ~E_NOTICE);
require_once __DIR__ . '/./pandocfilters.php';
require_once __DIR__ . '/./docxtableborders.php';

$markedTableCount = 0;

Pandoc_Filter::toJSONFilter(function ($type, $value, $format, $meta) use (&$markedTableCount) {

    // A Table's first value is its attributes: [id, classes, key-value pairs].
    if ('Table' == $type) {
        $id = docxTableMarkId($value[0][1], $markedTableCount + 1);
        if ($id !== null) {
            $markedTableCount++;
            $value[0][0] = $id;
            return (object) array('t' => 'Table', 'c' => $value);
        }
    }
});
