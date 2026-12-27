<?php
require_once __DIR__.'/proper-case.php';
// Current district supervision roster supplied by the division, 2026-10-31.
// Designation is independent of a person's substantive plantilla position.
function districtPsdsSeedRoster(): array {
    static $roster = [
        'ALANGALANG I'=>'JOEL RANES','ALANGALANG II'=>'OFELIA N. ALCOBER','ALANGALANG III'=>'EDGAR CATIVO',
        'BABATNGON I'=>'OLIVER ALVAREZ LAMPAYAN','BABATNGON II'=>'LIBERATO G. COBACHA',
        'PALO I'=>'PHILIP LIMBAGA TERAZA','PALO II'=>'MELFE GRACE ACEDILLO SANCHEZ','PALO III'=>'GLENDA ALAO DE VEYRA',
        'SAN MIGUEL'=>'JEANIA MENDOZA TISTON','STA FE'=>'BERDANDINO OBINA JR.','TANAUAN I'=>'EDGARDO ESPINA ALIZAR','TANAUAN II'=>'MARISA GREZOLA MARTILLO','TANAUAN III'=>'PAMELA SONGALIA ALMANZA','TOLOSA'=>'HEIDE MARIE C. LAGUNZAD',
        'BARUGO I'=>'AMALIA B. LAUSIN','BARUGO II'=>'WILFREDO AVORQUE','CAPOOCAN I'=>'ROLANDO SUSAYA','CAPOOCAN II'=>'JASMINE B. MISA','CARIGARA I'=>'EMERITO S. GAVIOLA','CARIGARA II'=>'JOVENA S. TADEFA','CARIGARA III'=>'MA. ELEANOR BODO MACALALAG','JARO I'=>'HERNANDO R. MIRANDA','JARO II'=>'LEONIDES LEGO','JARO III'=>'RAMIL P. BINGCO','PASTRANA'=>'LUCILA S. TRECEÑE','TUNGA'=>'AMBROSIO A. COQUIA JR.',
        'BURAUEN EAST'=>'LAURA L. CAGARA','BURAUEN NORTH'=>'RHODORA ARCEÑO','BURAUEN SOUTH'=>'REYNALDO P. RENOMERON','DAGAMI NORTH'=>'','DAGAMI SOUTH'=>'MA. GRACE S. MARBIBI','DULAG NORTH'=>'LERMA PEQUE','DULAG SOUTH'=>'RIZZA L. MAMITA','DULAG WEST'=>'SOLOMON C. ALCOBER','JULITA'=>'MELVIN G. AMARGO','LA PAZ I'=>'GLENDA A. JO','LA PAZ II'=>'MA. EDNA A. CALADES','TABONTABON'=>'MYRNA F. CANETE',
        'CALUBIAN NORTH'=>'MERLINDA C. BRANZUELA','CALUBIAN SOUTH'=>'FRANKLIN JOHN VIAGEDOR','LEYTE I'=>'ARMANDO S. QUILISADIO','LEYTE II'=>'LORIEBEL D. SAMANTE','SAN ISIDRO I'=>'ESTELITO D. BALMORIA','SAN ISIDRO II'=>'JULITA ASUERO','TABANGO NORTH'=>'LEAH MORILES MESA','TABANGO SOUTH'=>'MARIA NANCY B. PUNONG','VILLABA NORTH'=>'EMMARIE N. NEDIRA','VILLABA SOUTH'=>'MARILYN O. MARQUEZ',
        'ALBUERA NORTH'=>'DIVINA W. DALANON','ALBUERA SOUTH'=>'EVELYN R DEL PRADO','ISABEL I'=>'RENANTE M. PANCHO','ISABEL II'=>'MARCEL SHELLEN M. CORDETA','KANANGA I'=>'JOHN KENT V. JUANERO','KANANGA II'=>'CAREYNA R. MASBANG','KANANGA III'=>'ALLISON M. JUNIO','MATAG OB'=>'MAUREEN TABLA','MERIDA'=>'MELCANIE A MAUREAL','PALOMPON EAST'=>'','PALOMPON NORTH'=>'RICHARD E. LAURENTE','PALOMPON SOUTH'=>'EVA A. ALBAÑO',
        'ABUYOG EAST'=>'ERNESTO O. MAYOL','ABUYOG NORTH'=>'BELINDA IMPUESTO','ABUYOG SOUTH'=>'LEA A. ROBIN','ABUYOG WEST'=>'GREGORIO P. BETONIO','JAVIER I'=>'GLENDA SUYOM','JAVIER II'=>'GLENN DALE D. ESCASINAS','MACARTHUR I'=>'ARLENE S. DE PAZ','MACARTHUR II'=>'JOY I. DIOSO','MAHAPLAG I'=>'JENA B. ESTEMBER','MAHAPLAG II'=>'DENNIS S. DE CADIZ','MAYORGA'=>'MARICAR A. CABODIL',
        'BATO EAST'=>'AILEEN B. RELEVO — P IV / DIC','BATO WEST'=>'LEONCIA FELDA F. PARAN','HILONGOS EAST'=>'RUTH URGEL RETULLA','HILONGOS NORTH'=>'ARLENE B. YEE','HILONGOS SOUTH'=>'DIOSDADO GILDO PAVO JR','HINDANG'=>'ANGUSTIA C. GOTARDO','INOPACAN'=>'VIOLETA BOLDIOS','MATALOM NORTH'=>'ALMA FLOR J. SASTRE','MATALOM SOUTH'=>'NELSON L. NIEGAS',
    ];
    return $roster;
}

function districtPsdsKey(string $district): string {
    $key=preg_replace('/\s+/', ' ', trim(preg_replace('/[.\-]+/', ' ', strtoupper($district))));
    return $key==='SANTA FE'?'STA FE':$key;
}

function ensureDistrictSupervisorAssignments(PDO $pdo): void {
    static $ready=false;
    if($ready)return;
    $pdo->exec('CREATE TABLE IF NOT EXISTS district_supervisor_assignments (
        district_key VARCHAR(100) NOT NULL PRIMARY KEY,
        supervisor_name VARCHAR(255) NULL,
        personnel_id INT NULL,
        central_school_id INT NULL,
        designation_note VARCHAR(255) NULL,
        source_reference VARCHAR(255) NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    )');
    // Seed once; later database edits remain authoritative.
    if((int)$pdo->query('SELECT COUNT(*) FROM district_supervisor_assignments')->fetchColumn()===0){
        $insert=$pdo->prepare('INSERT IGNORE INTO district_supervisor_assignments (district_key,supervisor_name,designation_note,source_reference) VALUES (?,?,?,?)');
        $pdo->beginTransaction();
        try{foreach(districtPsdsSeedRoster() as $district=>$name){
            $note=null;if(str_contains($name,' — ')){[$name,$note]=explode(' — ',$name,2);}
            $insert->execute([$district,$name!==''?$name:null,$note,'Division current PSDS roster supplied 2026-10-31']);
        }$pdo->commit();}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    $ready=true;
}

function currentDistrictPsds(string $district): ?string {
    static $assignments=null;
    if($assignments===null){
        $pdo=db();ensureDistrictSupervisorAssignments($pdo);$assignments=[];
        foreach($pdo->query('SELECT district_key,supervisor_name,designation_note FROM district_supervisor_assignments')->fetchAll(PDO::FETCH_ASSOC) as $row){
            $name=properCaseName((string)($row['supervisor_name']??''));
            if($name!==''&&!empty($row['designation_note']))$name.=' — '.$row['designation_note'];
            $assignments[$row['district_key']]=$name;
        }
    }
    return $assignments[districtPsdsKey($district)]??null;
}
