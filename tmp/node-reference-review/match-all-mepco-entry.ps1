param([string]$Folder,[string]$ReferenceFolder,[string]$OutFile)
$ErrorActionPreference='Stop'
function Normalize-Code([string]$value) {
 $value=$value.Trim() -replace '(?i)^T\s*-?\s*','' -replace '\s',''
 return $value
}
$references=@{}
Get-ChildItem -LiteralPath $ReferenceFolder -File -Filter '*.json' | Where-Object Name -notmatch 'payload|^template|^roundtrip' | ForEach-Object {
 $report=Get-Content -LiteralPath $_.FullName -Raw | ConvertFrom-Json
 $table=$report.tables | Where-Object name -eq 'InstPrimaryTransformers'
 foreach($row in $table.rows) { $references[(Normalize-Code $row.UniqueDeviceId)]=[pscustomobject]@{Model=$report.file;Code=$row.UniqueDeviceId} }
}
if ($references.Count -ne 10) { throw 'Expected ten approved transformer IDs.' }
$dao=New-Object -ComObject DAO.DBEngine.120
$result=foreach($name in (Get-ChildItem -LiteralPath $Folder -File -Filter '*.mdb' | Sort-Object Name | ForEach-Object Name)){
 $db=$dao.OpenDatabase((Join-Path $Folder $name),$false,$true)
 try {
 $rs=$db.OpenRecordset('SELECT [Equip_Number],[Feeder],[Survey_Date],[S_E] FROM [Field_Data]',4)
 try {
  $count=0;$distinct=@{};$matches=@()
  while(!$rs.EOF){
   $count++
   $raw=[string]$rs.Fields.Item('Equip_Number').Value
   $code=Normalize-Code $raw
   if($code){$distinct[$code]=1}
   if($references.ContainsKey($code)){
    $matches += [pscustomobject]@{Approved=$references[$code].Model;Transformer=$references[$code].Code;Equip_Number=$raw.Trim();Feeder=([string]$rs.Fields.Item('Feeder').Value).Trim();Survey_Date=([string]$rs.Fields.Item('Survey_Date').Value).Trim();SE=([string]$rs.Fields.Item('S_E').Value).Trim()}
   }
   $rs.MoveNext()
  }
  $summary=@($matches | Group-Object Transformer | ForEach-Object {
   [pscustomobject]@{Approved=$_.Group[0].Approved;Transformer=$_.Name;Equip_Number=@($_.Group.Equip_Number|Sort-Object -Unique);Feeder=@($_.Group.Feeder|Sort-Object -Unique);Survey_Date=@($_.Group.Survey_Date|Sort-Object -Unique);Rows=$_.Count;Start=@($_.Group|Where-Object SE -eq 'S').Count;End=@($_.Group|Where-Object SE -eq 'E').Count}
  })
  [pscustomobject]@{File=$name;RowsScanned=$count;DistinctEquipNumbers=$distinct.Count;EquipNumbers=@($distinct.Keys | Sort-Object);Matches=$summary}
 } finally {$rs.Close()}
 } finally {$db.Close()}
}
$found=@($result | ForEach-Object {$_.Matches} | ForEach-Object Transformer)
$summary=[pscustomobject]@{Files=$result;Unmatched=@($references.Values|Where-Object Code -notin $found|Sort-Object Model)}
$summary | ConvertTo-Json -Depth 9 | Set-Content -LiteralPath $OutFile -Encoding UTF8
$summary | ConvertTo-Json -Depth 9
