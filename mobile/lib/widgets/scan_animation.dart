import 'package:material_ui/material_ui.dart';

import '../theme.dart';

/// Scanning panel shown while a check runs. Honours the OS "reduce motion" setting.
class ScanPanel extends StatefulWidget {
  const ScanPanel({super.key, required this.checkName, required this.label});
  final String checkName;
  final String label;
  @override
  State<ScanPanel> createState() => _ScanPanelState();
}

class _ScanPanelState extends State<ScanPanel> with SingleTickerProviderStateMixin {
  late final AnimationController _c = AnimationController(vsync: this, duration: const Duration(milliseconds: 1800));

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    MediaQuery.of(context).disableAnimations ? _c.stop() : _c.repeat();
  }

  @override
  void dispose() {
    _c.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final reduced = MediaQuery.of(context).disableAnimations;
    return Semantics(
      liveRegion: true,
      label: '${widget.label}. ${widget.checkName}',
      child: Container(
        height: 190,
        decoration: BoxDecoration(color: Ee.surface, borderRadius: BorderRadius.circular(Ee.radius), border: Border.all(color: Ee.cyan.withValues(alpha: 0.35))),
        clipBehavior: Clip.antiAlias,
        child: Stack(children: [
          Positioned.fill(child: CustomPaint(painter: _GridPainter())),
          if (!reduced)
            AnimatedBuilder(
              animation: _c,
              builder: (_, _) => Positioned(
                left: 0,
                right: 0,
                top: _c.value * 190 - 30,
                child: Container(
                  height: 30,
                  decoration: BoxDecoration(gradient: LinearGradient(begin: Alignment.topCenter, end: Alignment.bottomCenter, colors: [Ee.cyan.withValues(alpha: 0), Ee.cyan.withValues(alpha: 0.28)])),
                ),
              ),
            ),
          Center(
            child: Column(mainAxisSize: MainAxisSize.min, children: [
              Icon(Icons.radar, color: Ee.cyan, size: 38, semanticLabel: 'Scanning'),
              const SizedBox(height: 10),
              Text(widget.label, style: Ee.display(17)),
              const SizedBox(height: 4),
              Text(widget.checkName, style: const TextStyle(color: Ee.muted)),
              if (reduced) const Padding(padding: EdgeInsets.only(top: 12), child: SizedBox(width: 120, child: LinearProgressIndicator(color: Ee.cyan, backgroundColor: Ee.border))),
            ]),
          ),
        ]),
      ),
    );
  }
}

class _GridPainter extends CustomPainter {
  @override
  void paint(Canvas canvas, Size size) {
    final p = Paint()
      ..color = Ee.cyan.withValues(alpha: 0.06)
      ..strokeWidth = 1;
    for (double x = 0; x < size.width; x += 22) {
      canvas.drawLine(Offset(x, 0), Offset(x, size.height), p);
    }
    for (double y = 0; y < size.height; y += 22) {
      canvas.drawLine(Offset(0, y), Offset(size.width, y), p);
    }
  }

  @override
  bool shouldRepaint(covariant CustomPainter oldDelegate) => false;
}
