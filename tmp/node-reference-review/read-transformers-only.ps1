param([string]$Folder)
$ErrorActionPreference='Stop'
$dao=New-Object -ComObject DAO.DBEngine.120
foreach($name in @('CholistanT-1140518422','attached-r949')){
 $path=Join-Path $Folder ($name+'.mdb')
 $db=$dao.OpenDatabase($path,$false,$true)
 try {
  $definition=$db.TableDefs.Item('InstPrimaryTransformers')
  if ($definition.Connect -ne '') {throw 'Linked table'}
  $fields=@($definition.Fields | ForEach-Object { [ordered]@{name=$_.Name;type=$_.Type;size=$_.Size} })
  $records=$db.OpenRecordset('SELECT * FROM [InstPrimaryTransformers]',4)
  try {
   $rows=@(while(!$records.EOF) {
    $row=[ordered]@{}
    foreach($f in $records.Fields) { $row[$f.Name]=$f.Value }
    [pscustomobject]$row
    $records.MoveNext()
   })
  } finally {$records.Close()}
  [ordered]@{file=$name;fields=$fields;rows=$rows} | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath (Join-Path $Folder ($name+'.primary-transformers.json')) -Encoding UTF8
 } finally {$db.Close()}
}
