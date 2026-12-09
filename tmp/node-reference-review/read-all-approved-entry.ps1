param([string]$Folder,[string]$OutputFolder)
$ErrorActionPreference='Stop'
$dao=New-Object -ComObject DAO.DBEngine.120
$codes=@('11301214359','11120315632','11070115261','11120315628','11040315206','9270420041','6170315098','11100315420','11280115272','11291214281')
foreach($name in @('C0608','C0808','D0608','E0608')){
 $db=$dao.OpenDatabase((Join-Path $Folder ($name+'.mdb')),$false,$true)
 try {
  $rs=$db.OpenRecordset('SELECT [ID1],[ID],[Section_ID],[Sequence],[Feeder],[Group],[Survey_Date],[S_E],[GPS_WP],[GPS_NO],[Pole_Number],[Pole_Phase],[Pole_Use],[Pole_Type],[Con_Size_A],[Con_Size_B],[Con_Size_C],[Con_Size_N],[Equip_Type],[Equip_Number],[Equip_Size],[RS_Con],[RS_Con1],[RS_Con3],[SC_Con],[LC_Con],[SI_Con],[LI_Con],[PB_Con],[AG_Con],[ST_Con],[PV_Con],[PV_Size],[Feeder_Code],[x],[y] FROM [Field_Data] ORDER BY [ID1]',4)
  try{
   $rows=@(while(!$rs.EOF){
    $code=([string]$rs.Fields.Item('Equip_Number').Value).Trim() -replace '(?i)^T-',''
    if($code -in $codes){
     $row=[ordered]@{}
     foreach($f in $rs.Fields){$value=$f.Value; if($value -is [DBNull]){$value=$null};$row[$f.Name]=$value}
     [pscustomobject]$row
    }
    $rs.MoveNext()
   })
   $rows | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath (Join-Path $OutputFolder ($name+'.matched-field-data.json')) -Encoding UTF8
   Write-Output ($name+': '+$rows.Count+' matching source rows')
  } finally {$rs.Close()}
 } finally {$db.Close()}
}
