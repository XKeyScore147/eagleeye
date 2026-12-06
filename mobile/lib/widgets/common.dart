import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import '../api/api_client.dart';
import '../theme.dart';

/// Same names the admin API builder offers, mapped to Material icons.
IconData checkIcon(String? name) => switch (name) {
      'credit_card' => Icons.credit_card,
      'badge' => Icons.badge_outlined,
      'domain' => Icons.domain,
      'directions_car' => Icons.directions_car_outlined,
      'receipt_long' => Icons.receipt_long_outlined,
      'account_balance' => Icons.account_balance_outlined,
      'person_search' => Icons.person_search_outlined,
      'description' => Icons.description_outlined,
      _ => Icons.verified_outlined,
    };

class EeCard extends StatelessWidget {
  const EeCard({super.key, required this.child, this.padding = const EdgeInsets.all(16), this.onTap, this.highlight = false});
  final Widget child;
  final EdgeInsets padding;
  final VoidCallback? onTap;
  final bool highlight;

  @override
  Widget build(BuildContext context) {
    final box = Container(
      padding: padding,
      decoration: BoxDecoration(
        color: Ee.surface,
        borderRadius: BorderRadius.circular(Ee.radius),
        border: Border.all(color: highlight ? Ee.cyan.withValues(alpha: 0.45) : Ee.border),
      ),
      child: child,
    );
    if (onTap == null) return box;
    return Material(color: Colors.transparent, child: InkWell(borderRadius: BorderRadius.circular(Ee.radius), onTap: onTap, child: box));
  }
}

/// The angled "hero" panel used for balances, echoing the web portal's cut corners.
class AngledPanel extends StatelessWidget {
  const AngledPanel({super.key, required this.child});
  final Widget child;
  @override
  Widget build(BuildContext context) => ClipPath(
        clipper: _AngleClipper(),
        child: Container(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 20),
          decoration: BoxDecoration(
            gradient: LinearGradient(colors: [Ee.raised, Ee.surface], begin: Alignment.topLeft, end: Alignment.bottomRight),
            border: Border.all(color: Ee.cyan.withValues(alpha: 0.35)),
          ),
          child: child,
        ),
      );
}

class _AngleClipper extends CustomClipper<Path> {
  @override
  Path getClip(Size s) => Path()
    ..moveTo(0, 0)
    ..lineTo(s.width - 18, 0)
    ..lineTo(s.width, 18)
    ..lineTo(s.width, s.height)
    ..lineTo(18, s.height)
    ..lineTo(0, s.height - 18)
    ..close();
  @override
  bool shouldReclip(covariant CustomClipper<Path> oldClipper) => false;
}

enum Tone { green, amber, rose, cyan, neutral }

Color toneColor(Tone t) => switch (t) { Tone.green => Ee.green, Tone.amber => Ee.amber, Tone.rose => Ee.rose, Tone.cyan => Ee.cyan, Tone.neutral => Ee.muted };
IconData toneIcon(Tone t) => switch (t) {
      Tone.green => Icons.check_circle_outline,
      Tone.amber => Icons.schedule,
      Tone.rose => Icons.error_outline,
      Tone.cyan => Icons.info_outline,
      Tone.neutral => Icons.radio_button_unchecked,
    };

Tone statusTone(String? s) => switch (s) {
      'approved' || 'verified' || 'completed' || 'paid' => Tone.green,
      'pending_approval' || 'pending' || 'processing' || 'more_info_required' || 'created' => Tone.amber,
      'rejected' || 'suspended' || 'failed' => Tone.rose,
      _ => Tone.neutral,
    };

/// Colour + icon + text, never colour alone.
class StatusBadge extends StatelessWidget {
  const StatusBadge({super.key, required this.label, required this.tone, this.icon});
  final String label;
  final Tone tone;
  final IconData? icon;
  @override
  Widget build(BuildContext context) {
    final c = toneColor(tone);
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(color: c.withValues(alpha: 0.12), borderRadius: BorderRadius.circular(999), border: Border.all(color: c.withValues(alpha: 0.4))),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        Icon(icon ?? toneIcon(tone), size: 13, color: c),
        const SizedBox(width: 4),
        Text(label, style: TextStyle(color: c, fontSize: 12, fontWeight: FontWeight.w600)),
      ]),
    );
  }
}

class OutcomeBadge extends StatelessWidget {
  const OutcomeBadge({super.key, required this.outcome, this.inProgress = false});
  final String? outcome;
  final bool inProgress;
  @override
  Widget build(BuildContext context) {
    if (inProgress || outcome == null) return const StatusBadge(label: 'In progress', tone: Tone.amber, icon: Icons.schedule);
    return switch (outcome) {
      'verified' => const StatusBadge(label: 'Verified', tone: Tone.green, icon: Icons.check_circle_outline),
      'no_match' => const StatusBadge(label: 'No Match', tone: Tone.neutral, icon: Icons.block),
      _ => const StatusBadge(label: 'Failed', tone: Tone.rose, icon: Icons.cancel_outlined),
    };
  }
}

class Notice extends StatelessWidget {
  const Notice({super.key, required this.message, this.tone = Tone.rose, this.title, this.action});
  final String message;
  final String? title;
  final Tone tone;
  final Widget? action;
  @override
  Widget build(BuildContext context) {
    final c = toneColor(tone);
    return Container(
      width: double.infinity,
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: c.withValues(alpha: 0.1), borderRadius: BorderRadius.circular(Ee.radius), border: Border.all(color: c.withValues(alpha: 0.45))),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Icon(toneIcon(tone), color: c, size: 20),
        const SizedBox(width: 10),
        Expanded(
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            if (title != null) Text(title!, style: TextStyle(color: c, fontWeight: FontWeight.w600)),
            Text(message, style: const TextStyle(color: Ee.text, fontSize: 13.5)),
            if (action != null) Padding(padding: const EdgeInsets.only(top: 6), child: action),
          ]),
        ),
      ]),
    );
  }
}

class EmptyState extends StatelessWidget {
  const EmptyState({super.key, required this.icon, required this.title, this.message, this.action});
  final IconData icon;
  final String title;
  final String? message;
  final Widget? action;
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.symmetric(vertical: 40, horizontal: 24),
        child: Column(mainAxisSize: MainAxisSize.min, children: [
          Icon(icon, size: 36, color: Ee.muted),
          const SizedBox(height: 12),
          Text(title, style: Ee.display(16), textAlign: TextAlign.center),
          if (message != null) Padding(padding: const EdgeInsets.only(top: 6), child: Text(message!, style: const TextStyle(color: Ee.muted), textAlign: TextAlign.center)),
          if (action != null) Padding(padding: const EdgeInsets.only(top: 16), child: action),
        ]),
      );
}

class ErrorRetry extends StatelessWidget {
  const ErrorRetry({super.key, required this.message, required this.onRetry});
  final String message;
  final VoidCallback onRetry;
  @override
  Widget build(BuildContext context) => EmptyState(icon: Icons.cloud_off_outlined, title: 'Something went wrong', message: message, action: OutlinedButton(onPressed: onRetry, child: const Text('Try again')));
}

class Mono extends StatelessWidget {
  const Mono(this.text, {super.key, this.size = 13, this.color = Ee.text});
  final String text;
  final double size;
  final Color color;
  @override
  Widget build(BuildContext context) => Text(text, style: Ee.mono(size, color: color));
}

class CopyChip extends StatelessWidget {
  const CopyChip({super.key, required this.value, this.label});
  final String value;
  final String? label;
  @override
  Widget build(BuildContext context) => InkWell(
        borderRadius: BorderRadius.circular(6),
        onTap: () {
          Clipboard.setData(ClipboardData(text: value));
          ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('${label ?? 'Value'} copied')));
        },
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 2),
          child: Row(mainAxisSize: MainAxisSize.min, children: [Mono(value, color: Ee.cyan), const SizedBox(width: 6), const Icon(Icons.copy, size: 14, color: Ee.muted)]),
        ),
      );
}

class SectionTitle extends StatelessWidget {
  const SectionTitle(this.text, {super.key, this.trailing});
  final String text;
  final Widget? trailing;
  @override
  Widget build(BuildContext context) => Padding(
        padding: const EdgeInsets.only(top: 8, bottom: 10),
        child: Row(children: [Expanded(child: Text(text, style: Ee.display(16))), ?trailing]),
      );
}

/// Primary button with a spinner, so a second tap can't send a duplicate request.
class BusyButton extends StatelessWidget {
  const BusyButton({super.key, required this.label, required this.onPressed, this.busy = false, this.icon});
  final String label;
  final VoidCallback? onPressed;
  final bool busy;
  final IconData? icon;
  @override
  Widget build(BuildContext context) => FilledButton(
        onPressed: busy ? null : onPressed,
        child: busy
            ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2.4, color: Ee.ink))
            : Row(mainAxisAlignment: MainAxisAlignment.center, children: [if (icon != null) ...[Icon(icon, size: 20), const SizedBox(width: 8)], Flexible(child: Text(label, overflow: TextOverflow.ellipsis))]),
      );
}

String errorText(Object e) => e is ApiException ? e.message : 'Something went wrong. Please try again.';

void toast(BuildContext context, String message) => ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(message)));

const _months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
String formatDate(DateTime? d, {bool time = true}) {
  if (d == null) return '—';
  final h = d.hour % 12 == 0 ? 12 : d.hour % 12;
  final t = '$h:${d.minute.toString().padLeft(2, '0')} ${d.hour < 12 ? 'am' : 'pm'}';
  return '${d.day.toString().padLeft(2, '0')} ${_months[d.month - 1]} ${d.year}${time ? ', $t' : ''}';
}
