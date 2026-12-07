// Typed views over the EagleEye API. Money is always integer paise; `formatted` comes from the server.

T? _opt<T>(dynamic v, T Function(Map<String, dynamic>) f) =>
    v is Map ? f(Map<String, dynamic>.from(v)) : null;
List<T> _list<T>(dynamic v, T Function(Map<String, dynamic>) f) => v is List
    ? v.whereType<Map>().map((e) => f(Map<String, dynamic>.from(e))).toList()
    : <T>[];

class Money {
  const Money(this.paise, this.formatted);
  final int paise;
  final String formatted;
  factory Money.fromJson(Map<String, dynamic> j) => Money(
    (j['paise'] as num?)?.toInt() ?? 0,
    (j['formatted'] ?? '').toString(),
  );
  static Money of(dynamic v) =>
      _opt(v, Money.fromJson) ?? const Money(0, '₹0.00');
}

class User {
  User(this.j);
  final Map<String, dynamic> j;
  int get id => j['id'] as int;
  String get name => (j['name'] ?? '').toString();
  String get email => (j['email'] ?? '').toString();
  String get mobile => (j['mobile'] ?? '').toString();
  String get emailMasked => (j['email_masked'] ?? email).toString();
  String get mobileMasked => (j['mobile_masked'] ?? mobile).toString();
  bool get emailVerified => j['email_verified'] == true;
  bool get mobileVerified => j['mobile_verified'] == true;
  String get status => (j['status'] ?? 'incomplete').toString();
  String get statusLabel => (j['status_label'] ?? status).toString();
  bool get canRunChecks => j['can_run_checks'] == true;
}

class IdType {
  IdType(this.j);
  final Map<String, dynamic> j;
  String get code => j['code'].toString();
  String get name => j['name'].toString();
  bool get numberRequired => j['number_required'] == true;
  String? get pattern => j['number_pattern'] as String?;
  String? get hint => j['number_hint'] as String?;
  String get documentRequirement =>
      (j['document_requirement'] ?? 'required').toString();
}

class AppSettings {
  AppSettings(this.j);
  final Map<String, dynamic> j;
  List<IdType> get idTypes => _list(j['id_types'], IdType.new);
  String get termsVersion => j['policies']?['terms_version']?.toString() ?? '';
  String get privacyVersion =>
      j['policies']?['privacy_version']?.toString() ?? '';
  String get termsUrl => j['policies']?['terms_url']?.toString() ?? '';
  String get privacyUrl => j['policies']?['privacy_url']?.toString() ?? '';
  int get otpLength => (j['otp']?['length'] as num?)?.toInt() ?? 6;
  int get maxDocumentKb => (j['documents']?['max_kb'] as num?)?.toInt() ?? 5120;
  List<String> get documentTypes =>
      ((j['documents']?['types'] as List?) ??
              const ['jpg', 'jpeg', 'png', 'pdf'])
          .map((e) => e.toString())
          .toList();
  String get rechargeUrl => j['recharge']?['web_url']?.toString() ?? '';
  bool get registrationsOpen => j['registrations_open'] != false;
  String? get notice => (j['notice'] as String?)?.trim().isEmpty ?? true ? null : j['notice'] as String;
  String? get supportEmail => j['support']?['email'] as String?;
  String? get supportPhone => j['support']?['phone'] as String?;
}

class ContactState {
  ContactState(this.j);
  final Map<String, dynamic> j;
  bool get verified => j['verified'] == true;
  String get destination => (j['destination'] ?? '').toString();
  bool get codeSent => j['code_sent'] == true;
  int get resendAfter => (j['resend_after_seconds'] as num?)?.toInt() ?? 0;
}

class Requirement {
  Requirement(this.j);
  final Map<String, dynamic> j;
  String get key => j['key'].toString();
  String get label => j['label'].toString();
  bool get done => j['done'] == true;
  bool get requested => j['requested'] == true;
}

class DocumentInfo {
  DocumentInfo(this.j);
  final Map<String, dynamic> j;
  int get id => j['id'] as int;
  String get name => (j['name'] ?? 'Document').toString();
  String get side => (j['side'] ?? 'front').toString();
  int get sizeBytes => (j['size_bytes'] as num?)?.toInt() ?? 0;
}

class TimelineItem {
  TimelineItem(this.j);
  final Map<String, dynamic> j;
  String get label => j['label'].toString();
  String? get at => j['at'] as String?;
  String get state => (j['state'] ?? 'done').toString();
}

class Application {
  Application(this.j);
  final Map<String, dynamic> j;
  String get status => (j['status'] ?? 'incomplete').toString();
  String get statusLabel => (j['status_label'] ?? status).toString();
  String? get reviewerMessage => j['reviewer_message'] as String?;
  List<String> get requestedFields =>
      ((j['requested_fields'] as List?) ?? const [])
          .map((e) => e.toString())
          .toList();
  bool get editable => j['editable'] == true;
  // The server sends {code, name}; older responses sent the code alone.
  String? get idType {
    final t = j['details']?['id_type'];
    if (t is Map) return t['code']?.toString();
    return t?.toString();
  }

  String? get idTypeName {
    final t = j['details']?['id_type'];
    return t is Map ? t['name']?.toString() : null;
  }

  String? get idNumberMasked => j['details']?['id_number_masked'] as String?;
  String? get intendedUse => j['details']?['intended_use'] as String?;
  List<DocumentInfo> get documents =>
      _list(j['details']?['documents'], DocumentInfo.new);
  List<Requirement> get requirements =>
      _list(j['requirements'], Requirement.new);
  List<TimelineItem> get timeline => _list(j['timeline'], TimelineItem.new);
  bool done(String key) => requirements.any((r) => r.key == key && r.done);
  bool get readyToSubmit =>
      requirements.where((r) => r.key != 'submitted').every((r) => r.done);
}

class FieldOption {
  FieldOption(this.value, this.label);
  final String value;
  final String label;
}

class FormFieldDef {
  FormFieldDef(this.j);
  final Map<String, dynamic> j;
  String get key => j['key'].toString();
  String get label => (j['label'] ?? key).toString();
  String get type => (j['type'] ?? 'text').toString();
  bool get required => j['required'] == true;
  String? get hint => j['hint'] as String?;
  String? get placeholder => j['placeholder'] as String?;
  String? get pattern => j['pattern'] as String?;
  String? get patternMessage => j['pattern_message'] as String?;
  int? get minLength => (j['min_length'] as num?)?.toInt();
  int? get maxLength => (j['max_length'] as num?)?.toInt();
  String get transform => (j['transform'] ?? 'none').toString();
  List<FieldOption> get options => ((j['options'] as List?) ?? const [])
      .whereType<Map>()
      .map(
        (o) => FieldOption(
          o['value'].toString(),
          (o['label'] ?? o['value']).toString(),
        ),
      )
      .toList();
}

class CheckSummary {
  CheckSummary(this.j);
  final Map<String, dynamic> j;
  String get slug => j['slug'].toString();
  String get name => j['name'].toString();
  String get description => (j['description'] ?? '').toString();
  String? get icon => j['icon'] as String?;
  String? get category => j['category']?['name'] as String?;
  String? get categorySlug => j['category']?['slug'] as String?;
  Money get price => Money.of(j['price']);
}

class CheckDetail extends CheckSummary {
  CheckDetail(super.j);
  List<FormFieldDef> get fields =>
      _list(j['form']?['fields'], FormFieldDef.new);
  Map<String, dynamic>? get consent =>
      j['consent'] is Map ? Map<String, dynamic>.from(j['consent']) : null;
  bool get consentRequired => consent?['required'] == true;
  String get consentText => (consent?['text'] ?? '').toString();
  bool get purposeRequired => j['purpose_required'] == true;
  String get actionLabel =>
      (j['action_label'] ?? 'Run check for ${price.formatted}').toString();
}

class ResultField {
  ResultField(this.j);
  final Map<String, dynamic> j;
  String get label => j['label'].toString();
  String get value => (j['value'] ?? '').toString();
  bool get copyable => j['copyable'] == true;
  String? get section => (j['section'] as String?)?.trim().isEmpty ?? true
      ? null
      : (j['section'] as String).trim();
}

class ResultSection {
  ResultSection(this.j);
  final Map<String, dynamic> j;
  String get label => j['label'].toString();
  List<List<ResultField>> get items => ((j['items'] as List?) ?? const [])
      .whereType<List>()
      .map(
        (row) => row
            .whereType<Map>()
            .map((c) => ResultField(Map<String, dynamic>.from(c)))
            .toList(),
      )
      .toList();
}

class Run {
  Run(this.j);
  final Map<String, dynamic> j;
  String get reference => j['reference'].toString();
  String get checkName => j['check']?['name']?.toString() ?? '';
  String get checkSlug => j['check']?['slug']?.toString() ?? '';
  String? get checkIcon => j['check']?['icon'] as String?;
  String get status => (j['status'] ?? 'pending').toString();
  String? get outcome => j['outcome'] as String?;
  String get outcomeLabel => (j['outcome_label'] ?? '').toString();
  bool get inProgress => status == 'pending' || status == 'processing';
  Money get price => Money.of(j['price']);
  Money get charged => Money.of(j['charged']);
  String? get failureCode => j['failure']?['code'] as String?;
  String? get failureMessage => j['failure']?['message'] as String?;
  List<ResultField> get inputs => _list(j['inputs'], ResultField.new);
  List<ResultField> get fields =>
      _list(j['result']?['fields'], ResultField.new);
  List<ResultSection> get sections =>
      _list(j['result']?['rows'], ResultSection.new);
  bool get resultExpired => j['result_expired'] == true;
  bool get resultViewed => j['result_viewed'] == true;
  bool get resultAvailable => j['result_available'] == true;
  bool get hasResult => j['result'] != null;
  String? get providerReference => j['provider_reference'] as String?;
  DateTime? get createdAt =>
      DateTime.tryParse((j['created_at'] ?? '').toString())?.toLocal();
  int get pollAfterMs => (j['poll_after_ms'] as num?)?.toInt() ?? 1500;
}

class WalletSummary {
  WalletSummary(this.j);
  final Map<String, dynamic> j;
  Money get posted => Money.of(j['posted']);
  Money get reserved => Money.of(j['reserved']);
  Money get available => Money.of(j['available']);
  int get pendingChecks => (j['pending_checks'] as num?)?.toInt() ?? 0;
  bool get canRecharge => j['can_recharge'] == true;
  String get rechargeUrl => j['recharge']?['web_url']?.toString() ?? '';
  int get rechargeMinPaise => (j['recharge']?['min']?['paise'] as num?)?.toInt() ?? 10000;
  int get rechargeMaxPaise => (j['recharge']?['max']?['paise'] as num?)?.toInt() ?? 10000000;
  List<int> get rechargePresets => ((j['recharge']?['presets'] as List?) ?? const []).map((p) => ((p as Map)['paise'] as num).toInt()).toList();
}

class LedgerEntry {
  LedgerEntry(this.j);
  final Map<String, dynamic> j;
  bool get isCredit => j['direction'] == 'credit';
  String get label => (j['label'] ?? '').toString();
  String get typeLabel => (j['type_label'] ?? '').toString();
  Money get amount => Money.of(j['amount']);
  Money get balanceAfter => Money.of(j['balance_after']);
  String get reference => (j['reference'] ?? '').toString();
  String? get reason => j['reason'] as String?;
  DateTime? get createdAt =>
      DateTime.tryParse((j['created_at'] ?? '').toString())?.toLocal();
}

class Paged<T> {
  Paged(this.items, this.currentPage, this.lastPage);
  final List<T> items;
  final int currentPage;
  final int lastPage;
  bool get hasMore => currentPage < lastPage;
  static Paged<T> parse<T>(
    Map<String, dynamic> body,
    T Function(Map<String, dynamic>) f,
  ) {
    final meta = body['meta'] is Map ? body['meta'] as Map : const {};
    return Paged(
      _list(body['data'], f),
      (meta['current_page'] as num?)?.toInt() ?? 1,
      (meta['last_page'] as num?)?.toInt() ?? 1,
    );
  }
}
