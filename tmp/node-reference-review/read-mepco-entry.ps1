param([string]$Folder)
$ErrorActionPreference='Stop'
$dao=New-Object -ComObject DAO.DBEngine.120
foreach($name in @('A0808.mdb','A1308.mdb','A1408.mdb','A1508.mdb','A1608.mdb')){
 $path=Join-Path $Folder $name
 $db=$dao.OpenDatabase($path,$false,$true)
 try {
 foreach($table in $db.TableDefs){
  if ($table.Name -like 'MSys*' -or $table.Connect -ne '') {continue}
  $fields=@($table.Fields | ForEach-Object Name)
  if ($fields -contains 'Equip_Number') { [pscustomobject]@{file=$name;table=$table.Name;fields=$fields} | ConvertTo-Json -Compress }
 }
 } finally {$db.Close()}
}
