<?php
function sendOperationsWorkbook(array $sheets,string $filename): void {
    $encode=static fn($value)=>htmlspecialchars(preg_replace('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',(string)$value)??'',ENT_XML1|ENT_QUOTES,'UTF-8');
    $xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $main='http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office='http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $package='http://schemas.openxmlformats.org/package/2006/relationships';
    $content='application/vnd.openxmlformats-officedocument.spreadsheetml';
    $base=tempnam(sys_get_temp_dir(),'medcon_');
    if($base===false)throw new RuntimeException('Unable to create workbook.');
    $path=$base.'.zip';
    try {
        $zip=new PharData($path,0,null,Phar::ZIP);
        $names='';$relationships='';$types='';
        $index=0;
        foreach($sheets as $name=>$rows){
            $index++;
            $names.='<sheet name="'.$encode($name).'" sheetId="'.$index.'" r:id="rId'.$index.'"/>';
            $relationships.='<Relationship Id="rId'.$index.'" Type="'.$office.'/worksheet" Target="worksheets/sheet'.$index.'.xml"/>';
            $types.='<Override PartName="/xl/worksheets/sheet'.$index.'.xml" ContentType="'.$content.'.worksheet+xml"/>';
            $width=count($rows[0]);
            $columns='<cols><col min="1" max="'.$width.'" width="26" customWidth="1"/></cols>';
            $data='';
            foreach($rows as $offset=>$row){
                $number=$offset+1;
                $data.='<row r="'.$number.'">';
                foreach($row as $column=>$value){
                    $reference=chr(65+$column).$number;
                    if(is_numeric($value))$data.='<c r="'.$reference.'"><v>'.$value.'</v></c>';
                    else $data.='<c r="'.$reference.'" t="inlineStr"'.($offset===0?' s="1"':'').'><is><t xml:space="preserve">'.$encode($value).'</t></is></c>';
                }
                $data.='</row>';
            }
            $zip['xl/worksheets/sheet'.$index.'.xml']=$xml.'<worksheet xmlns="'.$main.'">
              <sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
              .$columns.'<sheetData>'.$data.'</sheetData><autoFilter ref="A1:'.chr(64+$width).count($rows).'"/></worksheet>';
        }
        $zip['xl/workbook.xml']=$xml.'<workbook xmlns="'.$main.'" xmlns:r="'.$office.'"><sheets>'.$names.'</sheets></workbook>';
        $zip['xl/_rels/workbook.xml.rels']=$xml.'<Relationships xmlns="'.$package.'">'.$relationships
            .'<Relationship Id="styles" Type="'.$office.'/styles" Target="styles.xml"/></Relationships>';
        $zip['_rels/.rels']=$xml.'<Relationships xmlns="'.$package.'"><Relationship Id="rId1" Type="'.$office.'/officeDocument" Target="xl/workbook.xml"/></Relationships>';
        $zip['[Content_Types].xml']=$xml.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
          <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
          <Default Extension="xml" ContentType="application/xml"/>
          <Override PartName="/xl/workbook.xml" ContentType="'.$content.'.sheet.main+xml"/>
          <Override PartName="/xl/styles.xml" ContentType="'.$content.'.styles+xml"/>'.$types.'</Types>';
        $zip['xl/styles.xml']=$xml.'<styleSheet xmlns="'.$main.'">
            <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>
            <fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF24477A"/><bgColor indexed="64"/></patternFill></fill></fills>
            <borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>
            <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
            <cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>
            <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
        unset($zip);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="'.$filename.'"');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
    } finally {
        if(is_file($path))unlink($path);
        unlink($base);
    }
}
