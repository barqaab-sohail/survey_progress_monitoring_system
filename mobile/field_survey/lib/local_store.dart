import 'dart:convert';
import 'dart:typed_data';
import 'package:path/path.dart' as p;
import 'package:sqflite/sqflite.dart';
import 'models.dart';

class LocalStore {
  LocalStore(this.database);
  final Database database;
  // Each row must fit in an Android SQLite CursorWindow, including on older phones.
  static const _chunkBytes = 128 * 1024;
  static const _createBootstrapChunks = '''
    CREATE TABLE bootstrap_chunks (
      scope TEXT NOT NULL, part INTEGER NOT NULL, data BLOB NOT NULL,
      downloaded_at TEXT NOT NULL, PRIMARY KEY (scope, part)
    )
  ''';
  static Future<LocalStore> open({
    DatabaseFactory? factory,
    String? path,
  }) async {
    final database = await (factory ?? databaseFactory).openDatabase(
      path ?? p.join(await getDatabasesPath(), 'field_surveys.db'),
      options: OpenDatabaseOptions(
        version: 4,
        onUpgrade: (db, oldVersion, _) async {
          if (oldVersion < 2) {
            await db.execute('ALTER TABLE attachments ADD COLUMN row_id TEXT');
          }
          if (oldVersion < 3) {
            await db.execute(
              'CREATE TABLE ht_updates (scope TEXT NOT NULL, uuid TEXT NOT NULL, data TEXT NOT NULL, state TEXT NOT NULL, outbound TEXT, error TEXT NOT NULL DEFAULT "", PRIMARY KEY(scope,uuid))',
            );
          }
          if (oldVersion < 4) {
            await db.execute(_createBootstrapChunks);
            // Slice the old JSON inside SQLite. Reading it into Dart first can
            // fail on the very databases this migration is meant to recover.
            await db.execute('''
              WITH RECURSIVE parts(scope, part, size) AS (
                SELECT scope, 0, length(CAST(data AS BLOB)) FROM bootstrap
                UNION ALL
                SELECT scope, part + 1, size FROM parts
                  WHERE (part + 1) * $_chunkBytes < size
              )
              INSERT INTO bootstrap_chunks (scope, part, data, downloaded_at)
              SELECT b.scope, p.part,
                     substr(CAST(b.data AS BLOB), p.part * $_chunkBytes + 1, $_chunkBytes),
                     b.downloaded_at
              FROM parts p JOIN bootstrap b ON b.scope = p.scope
            ''');
            await db.execute('DROP TABLE bootstrap');
          }
        },
        onCreate: (db, _) async {
          await db.execute(
            'CREATE TABLE ht_updates (scope TEXT NOT NULL, uuid TEXT NOT NULL, data TEXT NOT NULL, state TEXT NOT NULL, outbound TEXT, error TEXT NOT NULL DEFAULT "", PRIMARY KEY(scope,uuid))',
          );
          await db.execute(
            'CREATE TABLE surveys (scope TEXT NOT NULL, uuid TEXT NOT NULL, data TEXT NOT NULL, state TEXT NOT NULL, error TEXT NOT NULL DEFAULT "", updated_at TEXT NOT NULL, outbound TEXT, PRIMARY KEY(scope,uuid))',
          );
          await db.execute(_createBootstrapChunks);
          await db.execute(
            'CREATE TABLE attachments (uuid TEXT PRIMARY KEY, scope TEXT NOT NULL, survey_uuid TEXT NOT NULL, row_id TEXT, kind TEXT NOT NULL, path TEXT NOT NULL, state TEXT NOT NULL, error TEXT NOT NULL DEFAULT "")',
          );
          await db.execute(
            'CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)',
          );
        },
      ),
    );
    return LocalStore(database);
  }

  Future<Json?> bootstrap(String scope) async {
    final rows = await database.query(
      'bootstrap_chunks',
      where: 'scope = ?',
      whereArgs: [scope],
      orderBy: 'part',
    );
    if (rows.isEmpty) return null;
    final bytes = BytesBuilder(copy: false);
    for (final row in rows) {
      bytes.add(row['data'] as Uint8List);
    }
    final data = jsonDecode(utf8.decode(bytes.takeBytes())) as Json;
    data['_downloaded_at'] = rows.first['downloaded_at'];
    return data;
  }

  Future<List<Json>> htUpdates(String scope) async =>
      (await database.query(
            'ht_updates',
            where: 'scope = ?',
            whereArgs: [scope],
          ))
          .map(
            (row) => {
              'data': jsonDecode(row['data'] as String) as Json,
              'state': row['state'],
              'error': row['error'],
              'outbound': row['outbound'] == null
                  ? null
                  : jsonDecode(row['outbound'] as String),
            },
          )
          .toList();

  Future<void> saveHt(String scope, Json entry) async {
    await database.transaction((tx) async {
      final data = entry['data'] as Json;
      final previous = await tx.query(
        'ht_updates',
        where: 'scope = ? AND uuid = ?',
        whereArgs: [scope, data['client_uuid']],
      );
      if (previous.isNotEmpty &&
          (previous.first['outbound'] != null ||
              ['pending', 'verified'].contains(previous.first['state']) ||
              (parseIntegerId(
                        (jsonDecode(previous.first['data'] as String)
                            as Json)['base_revision'],
                      ) ??
                      0) !=
                  (parseIntegerId(data['base_revision']) ?? 0))) {
        throw StateError(
          'This HT update is queued or verified. Its saved copy is retained.',
        );
      }
      await tx.insert('ht_updates', {
        'scope': scope,
        'uuid': data['client_uuid'],
        'data': jsonEncode(data),
        'state': entry['state'],
        'error': entry['error'] ?? '',
        'outbound': entry['outbound'] == null
            ? null
            : jsonEncode(entry['outbound']),
      }, conflictAlgorithm: ConflictAlgorithm.replace);
    });
  }

  Future<void> acknowledgeHt(String scope, Json entry, Json reply) async {
    if (reply['client_uuid'] != entry['data']['client_uuid'] ||
        parseIntegerId(reply['revision']) == null) {
      throw const FormatException('The server did not confirm this HT update.');
    }
    await database.update(
      'ht_updates',
      {
        'data': jsonEncode({
          ...reply['payload'] as Json,
          'photos': entry['data']['photos'],
          'base_revision': reply['revision'],
          'review_note': reply['review_note'],
        }),
        'state': reply['status'],
        'error': '',
        'outbound': null,
      },
      where: 'scope = ? AND uuid = ? AND outbound = ?',
      whereArgs: [scope, reply['client_uuid'], jsonEncode(entry['outbound'])],
    );
  }

  Future<void> rejectHt(
    String scope,
    Json entry,
    String message, {
    bool correctable = false,
    bool conflict = false,
  }) async {
    await database.update(
      'ht_updates',
      {
        'error': message,
        'state': conflict
            ? 'conflict'
            : correctable
            ? 'draft'
            : 'queued',
        if (correctable) 'outbound': null,
      },
      where: 'scope = ? AND uuid = ? AND outbound = ?',
      whereArgs: [
        scope,
        entry['data']['client_uuid'],
        jsonEncode(entry['outbound']),
      ],
    );
  }

  Future<void> mergeHtReference(String scope, List<Json> updates) async {
    for (final reply in updates) {
      final uuid = reply['client_uuid'];
      final existing = await database.query(
        'ht_updates',
        where: 'scope = ? AND uuid = ?',
        whereArgs: [scope, uuid],
      );
      if (existing.isEmpty) continue;
      final row = existing.first;
      final data = jsonDecode(row['data'] as String) as Json;
      if (row['outbound'] != null ||
          row['state'] == 'draft' ||
          (parseIntegerId(data['base_revision']) ?? 0) >
              (parseIntegerId(reply['revision']) ?? 0)) {
        continue;
      }
      await database.update(
        'ht_updates',
        {
          'data': jsonEncode({
            ...reply['payload'] as Json,
            'photos': data['photos'],
            'base_revision': reply['revision'],
            'review_note': reply['review_note'],
          }),
          'state': reply['status'],
          'error': '',
        },
        where:
            'scope = ? AND uuid = ? AND data = ? AND outbound IS NULL AND state != ?',
        whereArgs: [scope, uuid, row['data'], 'draft'],
      );
    }
  }

  Future<void> cacheBootstrap(String scope, Json data) async {
    final bytes = utf8.encode(jsonEncode(data));
    final downloadedAt = DateTime.now().toIso8601String();
    await database.transaction((tx) async {
      await tx.delete(
        'bootstrap_chunks',
        where: 'scope = ?',
        whereArgs: [scope],
      );
      for (var start = 0; start < bytes.length; start += _chunkBytes) {
        final end = (start + _chunkBytes).clamp(0, bytes.length);
        await tx.insert('bootstrap_chunks', {
          'scope': scope,
          'part': start ~/ _chunkBytes,
          'data': Uint8List.sublistView(bytes, start, end),
          'downloaded_at': downloadedAt,
        });
      }
    });
  }

  SurveyRecord decode(Json row) => SurveyRecord(
    scope: row['scope'],
    data: normalizeSurveyRecordData(jsonDecode(row['data']) as Json),
    state: row['state'],
    error: row['error'],
    updatedAt: row['updated_at'],
    outbound: row['outbound'] == null
        ? null
        : jsonDecode(row['outbound']) as Json,
  );
  Future<List<SurveyRecord>> surveys(String scope) async =>
      (await database.query(
        'surveys',
        where: 'scope = ?',
        whereArgs: [scope],
        orderBy: 'updated_at DESC',
      )).map((row) => decode(row)).toList();
  Future<SurveyRecord?> survey(String scope, String id) async {
    final rows = await database.query(
      'surveys',
      where: 'scope = ? AND uuid = ?',
      whereArgs: [scope, id],
    );
    return rows.isEmpty ? null : decode(rows.first);
  }

  Future<void> put(DatabaseExecutor executor, SurveyRecord record) async {
    record.updatedAt = DateTime.now().toIso8601String();
    await executor.insert('surveys', {
      'scope': record.scope,
      'uuid': record.id,
      'data': jsonEncode(record.data),
      'state': record.state,
      'error': record.error,
      'updated_at': record.updatedAt,
      'outbound': record.outbound == null ? null : jsonEncode(record.outbound),
    }, conflictAlgorithm: ConflictAlgorithm.replace);
  }

  Future<void> ensureEditable(
    Transaction transaction,
    SurveyRecord record,
  ) async {
    final rows = await transaction.query(
      'surveys',
      where: 'scope = ? AND uuid = ?',
      whereArgs: [record.scope, record.id],
    );
    if (rows.isEmpty) return;
    final stored = decode(rows.first);
    if (stored.revision > 0 ||
        stored.state == 'synced' ||
        stored.outbound != null ||
        stored.state == 'conflict' ||
        stored.revision != record.revision) {
      throw StateError(
        'This survey changed during sync. Reopen it before editing; the saved version is preserved.',
      );
    }
  }

  Future<void> save(SurveyRecord record) async {
    await database.transaction((transaction) async {
      await ensureEditable(transaction, record);
      await ensureUniqueTransformer(transaction, record);
      await put(transaction, record);
    });
  }

  Future<void> ensureUniqueTransformer(
    DatabaseExecutor executor,
    SurveyRecord record,
  ) async {
    final original = await executor.query(
      'surveys',
      where: 'scope = ? AND uuid = ?',
      whereArgs: [record.scope, record.id],
    );
    // Historical duplicates stay editable; enforce uniqueness on new selections.
    if (original.isNotEmpty) {
      final old = decode(original.first).data;
      if (old['feeder_id'] == record.data['feeder_id'] &&
          old['transformer_id'] == record.data['transformer_id'] &&
          transformerIdentity(old['transformer_code']) ==
              transformerIdentity(record.data['transformer_code'])) {
        return;
      }
    }
    final others = await executor.query(
      'surveys',
      where: 'scope = ? AND uuid != ?',
      whereArgs: [record.scope, record.id],
    );
    if (others
        .map(decode)
        .any((other) => sameTransformer(other.data, record.data))) {
      throw const FormatException(
        'This transformer already has a saved survey on this phone. Open the saved survey to edit it.',
      );
    }
  }

  Future<void> queue(SurveyRecord record) async {
    final cached = await bootstrap(record.scope);
    final feeders = (cached?['feeders'] as List? ?? []).cast<Json>();
    final feeder = feeders
        .where((f) => f['id'] == record.data['feeder_id'])
        .firstOrNull;
    final equipment = (feeder?['entry_lookups']?['equipment_types'] as Map?)
        ?.keys
        .cast<String>();
    if (SurveyValidation.errors(
      record,
      submitting: true,
      equipmentCodes: equipment,
    ).isNotEmpty) {
      throw StateError(
        'Complete every S/E pair and required field before submitting. Your draft is retained.',
      );
    }
    final queued = record.clone();
    queued.data['status'] = 'submitted';
    queued.outbound = queued.payload(submitted: true);
    queued.state = 'queued';
    queued.error = '';
    await database.transaction((transaction) async {
      await ensureEditable(transaction, record);
      await ensureUniqueTransformer(transaction, record);
      await put(transaction, queued);
    });
    record.data = queued.data;
    record.outbound = queued.outbound;
    record.state = queued.state;
    record.error = queued.error;
  }

  Future<void> acknowledge(SurveyRecord record, int revision) async {
    // Outbound forms are immutable until acknowledgement, so a retry sends
    // identical UUID, base revision and content even after process death.
    await database.transaction((transaction) async {
      final rows = await transaction.query(
        'surveys',
        where: 'scope = ? AND uuid = ?',
        whereArgs: [record.scope, record.id],
      );
      if (rows.isEmpty) throw StateError('The queued survey is missing.');
      final latest = decode(rows.first);
      if (jsonEncode(latest.outbound) != jsonEncode(record.outbound)) {
        throw StateError(
          'The queued copy changed. Its data has been preserved.',
        );
      }
      latest.data['base_revision'] = revision;
      latest.state = 'synced';
      latest.error = '';
      latest.outbound = null;
      await put(transaction, latest);
      record.data = latest.data;
      record.state = latest.state;
      record.error = latest.error;
      record.outbound = null;
    });
  }

  Future<void> reject(
    SurveyRecord record,
    String message, {
    bool conflict = false,
    bool correctable = false,
  }) async {
    await database.transaction((transaction) async {
      final rows = await transaction.query(
        'surveys',
        where: 'scope = ? AND uuid = ?',
        whereArgs: [record.scope, record.id],
      );
      if (rows.isEmpty) return;
      final latest = decode(rows.first);
      if (jsonEncode(latest.outbound) != jsonEncode(record.outbound)) return;
      latest.error = message;
      latest.state = conflict ? 'conflict' : 'error';
      if (correctable) latest.outbound = null;
      await put(transaction, latest);
      record.error = latest.error;
      record.state = latest.state;
      record.outbound = latest.outbound;
    });
  }

  Future<List<String>> deleteUnsentSurvey(SurveyRecord record) async {
    return database.transaction((transaction) async {
      final rows = await transaction.query(
        'surveys',
        where: 'scope = ? AND uuid = ?',
        whereArgs: [record.scope, record.id],
      );
      if (rows.isEmpty) return <String>[];
      final latest = decode(rows.first);
      if (latest.revision > 0 || latest.state == 'synced') {
        throw StateError('A synced survey cannot be deleted.');
      }
      final attachments = await transaction.query(
        'attachments',
        columns: ['path'],
        where: 'scope = ? AND survey_uuid = ?',
        whereArgs: [record.scope, record.id],
      );
      await transaction.delete(
        'surveys',
        where: 'scope = ? AND uuid = ?',
        whereArgs: [record.scope, record.id],
      );
      await transaction.delete(
        'attachments',
        where: 'scope = ? AND survey_uuid = ?',
        whereArgs: [record.scope, record.id],
      );
      return attachments.map((row) => row['path'] as String).toList();
    });
  }

  Future<void> reopenWaitingSurvey(SurveyRecord record) async {
    await database.transaction((transaction) async {
      final rows = await transaction.query(
        'surveys',
        where: 'scope = ? AND uuid = ?',
        whereArgs: [record.scope, record.id],
      );
      if (rows.isEmpty) throw StateError('The waiting survey is missing.');
      final latest = decode(rows.first);
      if (latest.revision > 0 || latest.state == 'synced') {
        throw StateError('A synced survey cannot be edited.');
      }
      if (!['queued', 'error'].contains(latest.state) ||
          latest.outbound == null) {
        throw StateError(
          'This survey has no pending submission to edit. Reload it.',
        );
      }
      latest.outbound = null;
      latest.state = 'draft';
      latest.error = '';
      latest.data['status'] = 'draft';
      await put(transaction, latest);
    });
  }

  Future<List<Json>> attachments(String scope, String surveyId) async =>
      (await database.query(
        'attachments',
        where: 'scope = ? AND survey_uuid = ?',
        whereArgs: [scope, surveyId],
      )).map((row) => Map<String, dynamic>.from(row)).toList();
  Future<void> addAttachment(Json data) async {
    await database.insert(
      'attachments',
      data,
      conflictAlgorithm: ConflictAlgorithm.ignore,
    );
  }

  Future<void> attachmentState(String id, String state, String error) async {
    await database.update(
      'attachments',
      {'state': state, 'error': error},
      where: 'uuid = ?',
      whereArgs: [id],
    );
  }

  Future<bool> linkAttachment(
    SurveyRecord record,
    String id,
    String rowId,
  ) async {
    if (!record.rows.any((row) => row['row_id'] == rowId)) {
      throw const FormatException('Select a row in this survey.');
    }
    return await database.update(
          'attachments',
          {'row_id': rowId, 'error': '', 'state': 'pending'},
          where:
              'uuid = ? AND scope = ? AND survey_uuid = ? AND row_id IS NULL AND state IN (?,?)',
          whereArgs: [id, record.scope, record.id, 'pending', 'error'],
        ) ==
        1;
  }

  Future<bool> claimAttachment(String scope, String id) async =>
      await database.update(
        'attachments',
        {'state': 'uploading', 'error': ''},
        where: 'uuid = ? AND scope = ? AND state IN (?,?)',
        whereArgs: [id, scope, 'pending', 'error'],
      ) ==
      1;

  Future<void> recoverInterruptedUploads() async {
    await database.update(
      'attachments',
      {
        'state': 'error',
        'error': 'Upload interrupted. Photo preserved; retry Sync.',
      },
      where: 'state = ?',
      whereArgs: ['uploading'],
    );
  }

  Future<bool> deleteAttachment(String scope, String id) async {
    return await database.delete(
          'attachments',
          where: 'uuid = ? AND scope = ? AND state IN (?,?,?)',
          whereArgs: [id, scope, 'pending', 'error', 'conflict'],
        ) ==
        1;
  }

  Future<void> setSetting(String key, String? value) async {
    if (value == null) {
      await database.delete('settings', where: 'key = ?', whereArgs: [key]);
    } else {
      await database.insert('settings', {
        'key': key,
        'value': value,
      }, conflictAlgorithm: ConflictAlgorithm.replace);
    }
  }

  Future<String?> setting(String key) async {
    final result = await database.query(
      'settings',
      where: 'key = ?',
      whereArgs: [key],
    );
    return result.isEmpty ? null : result.first['value'] as String;
  }
}
