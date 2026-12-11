import 'package:material_ui/material_ui.dart';

import 'rafgo_tokens.dart';

/// Shared building blocks of the mobile redesign (ADR-047): gradient hero cards, tinted icon tiles,
/// section headers and the brand mark. Brand colours only; Almarai comes from the theme.

/// Accent colour that stays readable on the current surface (teal 700 in light, turquoise in dark).
Color rgAccentText(BuildContext context) =>
    Theme.of(context).brightness == Brightness.light ? RafGoLightPalette.accentText : RafGoDarkPalette.accentText;

const rgHeroGradient = LinearGradient(
  begin: AlignmentDirectional.topStart,
  end: AlignmentDirectional.bottomEnd,
  colors: [RafGoColors.brandNavy, Color(0xFF0E2A3A), RafGoColors.derivedTeal700],
  stops: [0, .55, 1.25],
);

/// Navy → teal card with soft decorative rings, used for the main highlight of a screen.
class RgHeroCard extends StatelessWidget {
  const RgHeroCard({super.key, required this.child, this.padding = const EdgeInsets.all(20)});
  final Widget child;
  final EdgeInsets padding;

  @override
  Widget build(BuildContext context) {
    return ClipRRect(
      borderRadius: BorderRadius.circular(RafGoRadius.xxl),
      child: DecoratedBox(
        decoration: const BoxDecoration(gradient: rgHeroGradient),
        child: Stack(
          children: [
            PositionedDirectional(end: -40, top: -50, child: _ring(150, 26, .10)),
            PositionedDirectional(end: 40, bottom: -70, child: _ring(120, 18, .06)),
            Padding(
              padding: padding,
              child: DefaultTextStyle.merge(style: const TextStyle(color: Colors.white), child: IconTheme.merge(data: const IconThemeData(color: Colors.white), child: child)),
            ),
          ],
        ),
      ),
    );
  }

  Widget _ring(double size, double width, double alpha) => Container(
        width: size,
        height: size,
        decoration: BoxDecoration(shape: BoxShape.circle, border: Border.all(color: RafGoColors.brandTurquoise.withValues(alpha: alpha), width: width)),
      );
}

/// Rounded square with a tinted background holding an icon.
class RgIconTile extends StatelessWidget {
  const RgIconTile(this.icon, {super.key, this.color, this.size = 44});
  final IconData icon;
  final Color? color;
  final double size;

  @override
  Widget build(BuildContext context) {
    final c = color ?? rgAccentText(context);
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(color: c.withValues(alpha: .12), borderRadius: BorderRadius.circular(size * .32)),
      child: Icon(icon, color: c, size: size * .5),
    );
  }
}

/// Bold section title with an optional trailing action.
class RgSectionHeader extends StatelessWidget {
  const RgSectionHeader(this.title, {super.key, this.trailing});
  final String title;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(top: 8, bottom: 10),
      child: Row(children: [Expanded(child: Text(title, style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800))), ?trailing]),
    );
  }
}

/// Small pill with an icon and a label, for task metadata.
class RgMetaPill extends StatelessWidget {
  const RgMetaPill(this.icon, this.label, {super.key, this.color});
  final IconData icon;
  final String label;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final c = color ?? theme.textTheme.bodySmall?.color ?? theme.colorScheme.onSurface;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
      decoration: BoxDecoration(color: c.withValues(alpha: .08), borderRadius: BorderRadius.circular(RafGoRadius.pill)),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        Icon(icon, size: 14, color: c),
        const SizedBox(width: 4),
        Text(label, style: theme.textTheme.labelSmall?.copyWith(color: c, fontWeight: FontWeight.w700)),
      ]),
    );
  }
}

/// RafGo mark: gradient square + wordmark (always LTR).
class RgBrandMark extends StatelessWidget {
  const RgBrandMark({super.key, this.onDark = false, this.size = 28});
  final bool onDark;
  final double size;

  @override
  Widget build(BuildContext context) {
    final go = onDark ? RafGoColors.brandTurquoise : rgAccentText(context);
    return Directionality(
      textDirection: TextDirection.ltr,
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        Container(
          width: size * 1.3,
          height: size * 1.3,
          alignment: Alignment.center,
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(size * .4),
            gradient: const LinearGradient(colors: [RafGoColors.brandTurquoise, RafGoColors.brandTeal]),
          ),
          child: Text('R', style: TextStyle(fontWeight: FontWeight.w800, fontSize: size * .7, color: RafGoColors.brandNavy)),
        ),
        SizedBox(width: size * .4),
        Text.rich(TextSpan(children: [
          TextSpan(text: 'Raf', style: TextStyle(color: onDark ? Colors.white : Theme.of(context).colorScheme.onSurface)),
          TextSpan(text: 'Go', style: TextStyle(color: go)),
        ]), style: TextStyle(fontSize: size, fontWeight: FontWeight.w800)),
      ]),
    );
  }
}
