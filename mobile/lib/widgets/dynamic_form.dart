import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../api/models.dart';
import '../theme.dart';

/// Applies the field's transform the same way the server does before validating.
String normaliseValue(FormFieldDef f, String raw) {
  var v = raw.trim();
  if (f.j['strip_spaces'] == true) v = v.replaceAll(RegExp(r'\s+'), '');
  if (f.transform == 'uppercase') v = v.toUpperCase();
  if (f.transform == 'lowercase') v = v.toLowerCase();
  return v;
}

/// Client-side checks mirror the server's FormSchema so most mistakes are caught before any money is reserved.
String? validateValue(FormFieldDef f, dynamic value) {
  if (f.type == 'checkbox') return f.required && value != true ? 'Please confirm ${f.label.toLowerCase()}.' : null;
  final v = value == null ? '' : normaliseValue(f, value.toString());
  if (v.isEmpty) return f.required ? '${f.label} is required.' : null;
  if (f.minLength != null && v.length < f.minLength!) return '${f.label} must be at least ${f.minLength} characters.';
  if (f.maxLength != null && v.length > f.maxLength!) return '${f.label} must be at most ${f.maxLength} characters.';
  if (f.type == 'number_text' && !RegExp(r'^[0-9]+$').hasMatch(v)) return '${f.label} must contain digits only.';
  if (f.type == 'dropdown' && f.options.isNotEmpty && !f.options.any((o) => o.value == v)) return 'Choose a valid ${f.label.toLowerCase()}.';
  if (f.pattern != null && f.pattern!.isNotEmpty) {
    try {
      if (!RegExp(f.pattern!).hasMatch(v)) return f.patternMessage ?? '${f.label} is not in the expected format.';
    } catch (_) {}
  }
  return null;
}

class DynamicForm extends StatelessWidget {
  const DynamicForm({super.key, required this.fields, required this.values, required this.errors, required this.onChanged, this.enabled = true});
  final List<FormFieldDef> fields;
  final Map<String, dynamic> values;
  final Map<String, String> errors;
  final void Function(String key, dynamic value) onChanged;
  final bool enabled;

  @override
  Widget build(BuildContext context) {
    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      for (final f in fields) Padding(padding: const EdgeInsets.only(bottom: 16), child: _field(context, f)),
    ]);
  }

  Widget _field(BuildContext context, FormFieldDef f) {
    final err = errors[f.key];
    final label = '${f.label}${f.required ? ' *' : ''}';
    switch (f.type) {
      case 'checkbox':
        return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          CheckboxListTile(
            value: values[f.key] == true,
            onChanged: enabled ? (v) => onChanged(f.key, v ?? false) : null,
            title: Text(label, style: const TextStyle(fontSize: 14)),
            subtitle: f.hint == null ? null : Text(f.hint!, style: const TextStyle(color: Ee.muted, fontSize: 12)),
            controlAffinity: ListTileControlAffinity.leading,
            contentPadding: EdgeInsets.zero,
          ),
          if (err != null) Text(err, style: const TextStyle(color: Ee.rose, fontSize: 12)),
        ]);
      case 'dropdown':
        return DropdownButtonFormField<String>(
          initialValue: values[f.key] as String?,
          items: [for (final o in f.options) DropdownMenuItem(value: o.value, child: Text(o.label))],
          onChanged: enabled ? (v) => onChanged(f.key, v) : null,
          decoration: InputDecoration(labelText: label, helperText: f.hint, errorText: err),
          dropdownColor: Ee.raised,
        );
      case 'date':
        final current = values[f.key] as String?;
        return InkWell(
          onTap: !enabled
              ? null
              : () async {
                  final now = DateTime.now();
                  final picked = await showDatePicker(context: context, firstDate: DateTime(1900), lastDate: DateTime(now.year + 30), initialDate: DateTime.tryParse(current ?? '') ?? now);
                  if (picked != null) onChanged(f.key, '${picked.year}-${picked.month.toString().padLeft(2, '0')}-${picked.day.toString().padLeft(2, '0')}');
                },
          child: InputDecorator(
            decoration: InputDecoration(labelText: label, helperText: f.hint, errorText: err, suffixIcon: const Icon(Icons.calendar_today_outlined, size: 18)),
            child: Text(current ?? (f.placeholder ?? 'Select a date'), style: TextStyle(color: current == null ? Ee.faint : Ee.text)),
          ),
        );
      default:
        return _TextFieldBox(field: f, label: label, error: err, initial: values[f.key]?.toString() ?? '', enabled: enabled, onChanged: (v) => onChanged(f.key, v));
    }
  }
}

class _TextFieldBox extends StatefulWidget {
  const _TextFieldBox({required this.field, required this.label, required this.error, required this.initial, required this.enabled, required this.onChanged});
  final FormFieldDef field;
  final String label;
  final String? error;
  final String initial;
  final bool enabled;
  final ValueChanged<String> onChanged;
  @override
  State<_TextFieldBox> createState() => _TextFieldBoxState();
}

class _TextFieldBoxState extends State<_TextFieldBox> {
  late final TextEditingController _c = TextEditingController(text: widget.initial);
  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final f = widget.field;
    final numeric = f.type == 'number_text';
    return TextField(
      controller: _c,
      enabled: widget.enabled,
      onChanged: widget.onChanged,
      style: Ee.mono(15),
      keyboardType: numeric ? TextInputType.number : TextInputType.text,
      textCapitalization: f.transform == 'uppercase' ? TextCapitalization.characters : TextCapitalization.none,
      autocorrect: false,
      enableSuggestions: false,
      inputFormatters: [
        if (numeric) FilteringTextInputFormatter.digitsOnly,
        if (f.transform == 'uppercase') _UpperCase(),
        if (f.maxLength != null) LengthLimitingTextInputFormatter(f.maxLength! + 4),
      ],
      decoration: InputDecoration(labelText: widget.label, hintText: f.placeholder, helperText: f.hint, errorText: widget.error),
    );
  }
}

class _UpperCase extends TextInputFormatter {
  @override
  TextEditingValue formatEditUpdate(TextEditingValue oldValue, TextEditingValue newValue) => newValue.copyWith(text: newValue.text.toUpperCase());
}
