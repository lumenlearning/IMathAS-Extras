<?php
// Never print errors into the response; they corrupt the .docx download. They are still logged.
ini_set('display_errors', 0);
error_reporting(E_ALL);
if (empty($_POST['html'])) {
	echo "No html";
 exit;
}

//utility

// pandoc runs with --sandbox and cannot read image files, so graphs are embedded as data URIs.
function pngdatauri($path) {
	return 'data:image/png;base64,'.base64_encode(file_get_contents($path));
}

function filtergraph($str) {
	if (strpos($str,'embed')!==FALSE) {
		$str = preg_replace_callback('/<\s*embed.*?sscr=(.)(.+?)\1(.*?)>/','svgfiltersscrcallback',$str);
		$str = preg_replace_callback('/<\s*embed.*?script=(.)(.+?)\1(.*?)>/','svgfilterscriptcallback',$str);
	}
	return $str;
}
function svgfiltersscrcallback($arr) {
	global $imgcnt, $shortname, $AS;
	if (trim($arr[2])=='') {return $arr[0];}
	$alt = 'Graphs';
	if (preg_match('/alt="(.*?)"/', $arr[3], $m)) {
		$alt = $m[1];
	}
	if (strpos($arr[0],'style')!==FALSE) {
		$sty = preg_replace('/.*style\s*=\s*(.)(.+?)\1.*/',"$2",$arr[0]);
	} else {
		$sty = "vertical-align: middle;";
	}
	
	$AS->AStoIMG(300,300);
	$AS->processShortScript($arr[2]);
	$imgname = $shortname.$imgcnt;
	$imgcnt++;
	$AS->outputimage('./imgs/'.$imgname.'.png');
	
	return ('<img src="'.pngdatauri('./imgs/'.$imgname.'.png').'" style="'.$sty.'" alt="'.$alt.'"/>');
}
function svgfilterscriptcallback($arr) {
	global $imgcnt,$shortname, $AS;
	if (trim($arr[2])=='') {return $arr[0];}
	$alt = 'Graphs';
	if (preg_match('/alt="(.*?)"/', $arr[3], $m)) {
		$alt = $m[1];
	}
	$w = preg_replace('/.*\bwidth\s*=\s*.?(\d+).*/',"$1",$arr[0]);
	$h = preg_replace('/.*\bheight\s*=\s*.?(\d+).*/',"$1",$arr[0]);
	
	if (strpos($arr[0],'style')!==FALSE) {
		$sty = preg_replace('/.*style\s*=\s*(.)(.+?)\1.*/',"$2",$arr[0]);
	} else {
		$sty = "vertical-align: middle;";
	}
	$fn = md5($arr[2].$w.$h);
		
	if (isset($_POST['doubleimgs'])) {
		$AS->AStoIMG(2*$w+0,2*$h+0);
	} else {
		$AS->AStoIMG($w+0,$h+0);
	}
	if (isset($_POST['darkgrid'])) {
		$AS->setGridColor("darkgray");
	}
	$AS->processScript($arr[2]);
	$imgname = $shortname.$imgcnt;
	$imgcnt++;
	$AS->outputimage('./imgs/'.$imgname.'.png');
	
	// A graph too wide for its table column is still drawn at full size, so its labels stay
	// readable, and shown smaller: pandoc sizes the image from these attributes.
	$imgsize = '';
	$scale = docxgraphscale(substr($arr[0], 0, strpos($arr[0], 'script=')).$arr[3]);
	if ($scale !== null) {
		$drawnsize = isset($_POST['doubleimgs']) ? 2 : 1;
		$imgsize = ' width="'.(int)round($drawnsize*$w*$scale).'" height="'.(int)round($drawnsize*$h*$scale).'"';
	}

	return ('<img src="'.pngdatauri('./imgs/'.$imgname.'.png').'" style="'.$sty.'" alt="'.$alt.'"'.$imgsize.'/>');
}
/**
 * Returns how much smaller to show a graph in the Word file, or null to show it at the size it is drawn.
 *
 * OHM gives a graph that is too wide for its table column a data-docx-scale attribute (more
 * than 0, at most 1). The attribute name must not contain "width", "height", "style" or "alt":
 * svgfilterscriptcallback() looks for those anywhere in the embed tag.
 *
 * @param string $attributes The graph's embed tag without its script, which could contain any text.
 *
 * @return float|null The scale, or null when the attribute is missing or out of range.
 */
function docxgraphscale($attributes) {
	if (!preg_match('/\sdata-docx-scale\s*=\s*["\']?([0-9]*\.?[0-9]+)/', $attributes, $m)) {
		return null;
	}
	$scale = (float)$m[1];
	return ($scale > 0 && $scale <= 1) ? $scale : null;
}


//back to the action
if (!empty($_POST['title'])) {
 $outname = preg_replace('/\W/','',$_POST['title']);
} else {
 $outname = 'convertedfile';
}

$html = $_POST['html'];
$html = str_replace('&nbsp;',' ',$html);

$imgcnt = 0;
$shortname = uniqid();
$filename = '../datatmp/'.$shortname;

$svgimgcnt = 0;
$html = preg_replace_callback('|<img[^>]*?mimetex.*?\?(.*?)"[^>]*?>|sm', function($matches) {
		return '\\\\('.urldecode($matches[1]).'\\\\)';
	},
	$html);
if (isset($_POST['convertsvg'])) {
	$html = preg_replace_callback('|<svg.*?</svg>|sm', function($matches) {
		global $svgimgcnt;
		file_put_contents("../datatmp/img$svgimgcnt.svg", $matches[0]);
		//exec("/usr/bin/convert ../datatmp/img$svgimgcnt.svg ../datatmp/img$svgimgcnt.ps");
		//exec("/usr/bin/pstoedit -f emf ../datatmp/img$svgimgcnt.ps ../datatmp/img$svgimgcnt.emf");
		exec("/usr/bin/uniconvertor ../datatmp/img$svgimgcnt.svg ../datatmp/img$svgimgcnt.pdf");
		return '<img src="img'.$svgimgcnt.'.pdf"/>';
		$svgimgcnt++;
	  },
	  $html);
} else {
	$graphfilterdir = '.';
	$html = preg_replace('|<svg.*?</svg>|sm','[IMAGE - REPLACE]', $html);
	include("asciisvgimg.php");
	$AS = new AStoIMG;
	$html = filtergraph($html);
}

// pandoc runs with --sandbox and cannot fetch images; embed the ones from allowlisted hosts.
require_once("remoteimages.php");
$html = inlineRemoteImages($html);

file_put_contents($filename.'.html', $html);

if (isset($_POST['convertsvg'])) {
	exec('/usr/bin/pandoc --sandbox '.$filename.'.html -f html+tex_math_double_backslash -o '.$filename.'.tex');
	exec('/usr/bin/pandoc --sandbox '.$filename.'.tex --filter=pagebreak.php -o '.$filename.'.docx');
} else {
	exec('/usr/bin/pandoc --sandbox '.$filename.'.html -f html+tex_math_double_backslash --filter=pagebreak.php --filter=tableborders.php -o '.$filename.'.docx');
	// Pandoc ignores HTML table borders and gives every table the same width; add borders to,
	// and widen, the tables marked by tableborders.php.
	require_once("docxtableborders.php");
	updateMarkedDocxTables($filename.'.docx');
}
	
header("Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document");
header('Content-Disposition: attachment; filename="'.$outname.'.docx"');
header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
header('Pragma: public');
header('Content-Length: '.filesize($filename.'.docx'));
readfile($filename.'.docx');
//unlink($filename.'.html');
//unlink($filename.'.docx');
if (isset($_POST['convertsvg'])) {
	unlink($filename.'.tex');
	for ($i=0;$i<$svgimgcnt;$i++) {
		unlink("../datatmp/img$i.svg");
		unlink("../datatmp/img$i.eps");
	}
} else {
	for ($i=0;$i<$imgcnt;$i++) {
		unlink("./imgs/$shortname$i.png");
	}
}
exit;
?>
