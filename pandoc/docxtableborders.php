<?php
/**
 * Changes the tables marked by the tableborders.php pandoc filter: adds cell borders, and
 * widens the column grid.
 */

/** Class the HTML puts on a table that should have cell borders in the Word file. */
const TABLE_BORDERS_CLASS = 'table-borders';

/**
 * Class the HTML puts on a table whose columns should add up to TABLE_FULL_WIDTH_TWIPS
 * instead of pandoc's fixed 7920 twips (5.5 in). The HTML sets the column proportions with
 * <col width="N%"> elements.
 */
const TABLE_FULL_WIDTH_CLASS = 'table-full-width';

/**
 * Width of a full-width table's grid: 6.25 in, which fits the text width of Letter (6.5 in)
 * and A4 (6.27 in) pages with 1 in margins. OHM sizes the columns of tables with graphs for
 * this width.
 */
const TABLE_FULL_WIDTH_TWIPS = 9000;

/** Thin single lines around and between all cells (sz is in eighths of a point). */
const TABLE_BORDERS_XML = '<w:tblBorders>'
	. '<w:top w:val="single" w:sz="4" w:space="0" w:color="auto" />'
	. '<w:left w:val="single" w:sz="4" w:space="0" w:color="auto" />'
	. '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="auto" />'
	. '<w:right w:val="single" w:sz="4" w:space="0" w:color="auto" />'
	. '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="auto" />'
	. '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="auto" />'
	. '</w:tblBorders>';

/**
 * Returns the id tableborders.php gives a table, or null when the table needs no changes.
 *
 * The id is "table", then "Borders" and/or "FullWidth" for the changes the table needs, then
 * a number: for example "tableBordersFullWidth3". It must start with a letter: pandoc
 * replaces other bookmark names (Word's rule) with a hash.
 *
 * @param string[] $classes The table's classes.
 * @param int      $number  A number that makes the id unique in the document.
 *
 * @return string|null The id, or null when the table has none of the classes.
 */
function docxTableMarkId($classes, $number) {
	$changes = '';
	if (in_array(TABLE_BORDERS_CLASS, $classes, true)) {
		$changes .= 'Borders';
	}
	if (in_array(TABLE_FULL_WIDTH_CLASS, $classes, true)) {
		$changes .= 'FullWidth';
	}
	return $changes === '' ? null : 'table' . $changes . $number;
}

/**
 * Changes the marked tables in a .docx file, and removes their bookmarks.
 *
 * Each marked table follows a bookmark named by docxTableMarkId(), optionally preceded by
 * "_" (pandoc 3.14 writes table bookmarks as hidden bookmarks, whose names start with an
 * underscore). Borders go into the
 * table's own properties, where the Word schema puts them (before shd, tblLayout,
 * tblCellMar and tblLook). A full-width table's grid columns are scaled to add up to
 * TABLE_FULL_WIDTH_TWIPS, keeping their proportions. Leaves the file unchanged if it cannot
 * be read (or ZipArchive is missing).
 *
 * @param string $docxFile Path of the .docx file to update in place.
 */
function updateMarkedDocxTables($docxFile) {
	if (!class_exists('ZipArchive')) {
		return;
	}
	$zip = new ZipArchive();
	if ($zip->open($docxFile) !== true) {
		return;
	}
	$xml = $zip->getFromName('word/document.xml');
	if ($xml !== false && preg_match('#w:name="_?table#', $xml)) {
		$bookmarkIds = array();
		$updated = preg_replace_callback(
			'#<w:bookmarkStart\b[^>]*\bw:name="_?table(Borders)?(FullWidth)?\d+"[^>]*/>(\s*<w:tbl>\s*<w:tblPr>)(.*?</w:tblPr>)(\s*<w:tblGrid>.*?</w:tblGrid>)?#s',
			function ($match) use (&$bookmarkIds) {
				$borders = $match[1] !== '';
				$fullWidth = $match[2] !== '';
				if (!$borders && !$fullWidth) {
					// Some other bookmark, such as one from an element id.
					return $match[0];
				}
				if (preg_match('#\bw:id="(\d+)"#', $match[0], $id)) {
					$bookmarkIds[] = $id[1];
				}
				$properties = $match[4];
				if ($borders) {
					$properties = preg_replace('#<w:(?:shd|tblLayout|tblCellMar|tblLook)\b|</w:tblPr>#', TABLE_BORDERS_XML . '$0', $properties, 1);
				}
				$grid = isset($match[5]) ? $match[5] : '';
				if ($fullWidth) {
					$grid = widenDocxTableGrid($grid);
				}
				return $match[3] . $properties . $grid;
			},
			$xml);
		foreach ($bookmarkIds as $id) {
			if ($updated !== null) {
				$updated = preg_replace('#<w:bookmarkEnd\b[^>]*\bw:id="' . $id . '"[^>]*/>#', '', $updated);
			}
		}
		// On a regex failure (such as a backtrack limit), keep the file as pandoc wrote it.
		if ($updated !== null) {
			$zip->addFromString('word/document.xml', $updated);
		}
	}
	$zip->close();
}

/**
 * Scales a table's grid columns to add up to TABLE_FULL_WIDTH_TWIPS, keeping their proportions.
 *
 * Each column ends where its scaled running total ends, so rounding never changes the total.
 *
 * @param string $gridXml The table's <w:tblGrid> element.
 *
 * @return string The grid with new column widths; unchanged when it has no columns.
 */
function widenDocxTableGrid($gridXml) {
	if (!preg_match_all('#<w:gridCol\b[^>]*\bw:w="(\d+)"#', $gridXml, $widths)) {
		return $gridXml;
	}
	$total = array_sum($widths[1]);
	if ($total <= 0) {
		return $gridXml;
	}
	$runningTotal = 0;
	$scaledEnd = 0;
	$widened = preg_replace_callback('#(<w:gridCol\b[^>]*\bw:w=")(\d+)(")#', function ($column) use ($total, &$runningTotal, &$scaledEnd) {
		$runningTotal += $column[2];
		$end = (int) round($runningTotal * TABLE_FULL_WIDTH_TWIPS / $total);
		$width = $end - $scaledEnd;
		$scaledEnd = $end;
		return $column[1] . $width . $column[3];
	}, $gridXml);
	return $widened === null ? $gridXml : $widened;
}
