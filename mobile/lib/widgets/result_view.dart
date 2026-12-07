import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../api/models.dart';
import '../theme.dart';
import 'common.dart';

/// Outcome first (icon + label + colour), then amount charged, then the mapped fields.
class OutcomeHeader extends StatelessWidget {
  const OutcomeHeader({super.key, required this.run});
  final Run run;
  @override
  Widget build(BuildContext context) {
    final (label, icon, color, sub) = switch (run.outcome) {
      'verified' => (
        'Verified',
        Icons.check_circle,
        Ee.green,
        'Details confirmed with the source.',
      ),
      'no_match' => (
        'No Match',
        Icons.block,
        Ee.text,
        'The source returned no record for these details.',
      ),
      _ => (
        'Failed',
        Icons.cancel,
        Ee.rose,
        run.failureMessage ??
            'The check could not be completed. You were not charged.',
      ),
    };
    return Semantics(
      container: true,
      label: 'Result: $label',
      child: Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(
          color: (run.outcome == 'no_match'
              ? Ee.raised
              : color.withValues(alpha: 0.1)),
          borderRadius: BorderRadius.circular(Ee.radius),
          border: Border.all(
            color: run.outcome == 'no_match'
                ? Ee.borderStrong
                : color.withValues(alpha: 0.5),
          ),
        ),
        child: Row(
          children: [
            Icon(icon, color: color, size: 40),
            const SizedBox(width: 14),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(label, style: Ee.display(26, color: color)),
                  Text(
                    run.checkName,
                    style: const TextStyle(fontWeight: FontWeight.w500),
                  ),
                  const SizedBox(height: 2),
                  Text(
                    sub,
                    style: const TextStyle(color: Ee.muted, fontSize: 12.5),
                  ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class ResultBody extends StatelessWidget {
  const ResultBody({super.key, required this.run});
  final Run run;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        OutcomeHeader(run: run),
        const SizedBox(height: 12),
        Row(
          children: [
            Expanded(
              child: EeCard(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Amount charged',
                      style: TextStyle(color: Ee.muted, fontSize: 12),
                    ),
                    Text(run.charged.formatted, style: Ee.display(20)),
                    if (run.charged.paise == 0 && !run.inProgress)
                      Text(
                        'Hold of ${run.price.formatted} released',
                        style: const TextStyle(color: Ee.muted, fontSize: 11.5),
                      ),
                  ],
                ),
              ),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: EeCard(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text(
                      'Reference ID',
                      style: TextStyle(color: Ee.muted, fontSize: 12),
                    ),
                    CopyChip(value: run.reference, label: 'Reference'),
                    Text(
                      formatDate(run.createdAt),
                      style: const TextStyle(color: Ee.muted, fontSize: 11.5),
                    ),
                  ],
                ),
              ),
            ),
          ],
        ),
        if (run.hasResult) ...[
          const SizedBox(height: 12),
          const Notice(
            tone: Tone.amber,
            message: 'This result is shown only once. Copy or note what you need now: it will not be shown again after you leave this screen.',
          ),
        ],
        if (run.resultViewed) ...[
          const SizedBox(height: 12),
          const Notice(
            tone: Tone.cyan,
            message: 'This result was shown once and is not shown again. The record of the check stays in your history.',
          ),
        ],
        if (run.resultExpired) ...[
          const SizedBox(height: 12),
          const Notice(
            tone: Tone.cyan,
            message: 'Result details are no longer stored under the retention policy. The outcome and charge remain on record.',
          ),
        ],
        // Consecutive fields with the same section share a heading and a card.
        for (final group in _groupBySection(run.fields)) ...[
          const SizedBox(height: 16),
          if (group.section != null) ...[
            Text(group.section!, style: Ee.display(15)),
            const SizedBox(height: 8),
          ],
          EeCard(
            padding: EdgeInsets.zero,
            child: Column(
              children: [
                for (var i = 0; i < group.fields.length; i++) ...[
                  if (i > 0) const Divider(),
                  _FieldRow(field: group.fields[i]),
                ],
              ],
            ),
          ),
        ],
        for (final s in run.sections) ...[
          const SizedBox(height: 16),
          Text(s.label, style: Ee.display(15)),
          const SizedBox(height: 8),
          for (final row in s.items)
            Padding(
              padding: const EdgeInsets.only(bottom: 8),
              child: EeCard(
                padding: const EdgeInsets.symmetric(
                  horizontal: 12,
                  vertical: 8,
                ),
                child: Column(
                  children: [
                    for (final c in row)
                      Padding(
                        padding: const EdgeInsets.symmetric(vertical: 3),
                        child: Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            SizedBox(
                              width: 110,
                              child: Text(
                                c.label,
                                style: const TextStyle(
                                  color: Ee.muted,
                                  fontSize: 12.5,
                                ),
                              ),
                            ),
                            Expanded(
                              child: Text(
                                c.value,
                                style: const TextStyle(fontSize: 13.5),
                                textAlign: TextAlign.right,
                              ),
                            ),
                          ],
                        ),
                      ),
                  ],
                ),
              ),
            ),
        ],
        if (run.inputs.isNotEmpty) ...[
          const SizedBox(height: 12),
          Text(
            'Checked: ${run.inputs.map((i) => '${i.label} ${i.value}').join(' · ')}',
            style: const TextStyle(color: Ee.muted, fontSize: 12),
          ),
        ],
      ],
    );
  }
}

class _FieldRow extends StatelessWidget {
  const _FieldRow({required this.field});
  final ResultField field;
  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
    child: Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(
          flex: 2,
          child: Text(
            field.label,
            style: const TextStyle(color: Ee.muted, fontSize: 13),
          ),
        ),
        const SizedBox(width: 12),
        Expanded(
          flex: 3,
          child: SelectableText(
            field.value,
            style: const TextStyle(fontWeight: FontWeight.w500),
          ),
        ),
        if (field.copyable)
          IconButton(
            visualDensity: VisualDensity.compact,
            tooltip: 'Copy ${field.label}',
            icon: const Icon(Icons.copy, size: 16, color: Ee.muted),
            onPressed: () {
              Clipboard.setData(ClipboardData(text: field.value));
              toast(context, '${field.label} copied');
            },
          ),
      ],
    ),
  );
}

class _FieldGroup {
  _FieldGroup(this.section);
  final String? section;
  final List<ResultField> fields = [];
}

List<_FieldGroup> _groupBySection(List<ResultField> fields) {
  final groups = <_FieldGroup>[];
  for (final f in fields) {
    if (groups.isEmpty || groups.last.section != f.section) {
      groups.add(_FieldGroup(f.section));
    }
    groups.last.fields.add(f);
  }
  return groups;
}
