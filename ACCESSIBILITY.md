# Accessibility Statement

## Commitment

**AiPBX** is committed to making its web portal, softphone interface, and administration tools usable by as many people as possible, including administrators, call-center agents, and end users who rely on keyboard navigation or assistive technologies. We aim to follow the **Web Content Accessibility Guidelines (WCAG) 2.1 Level AA** where practical across our UI components.

## Supported Environments

The AiPBX web portal is designed to work with modern, standards-compliant browsers and assistive technologies:

- **Browsers:** Current versions of Google Chrome, Mozilla Firefox, Microsoft Edge, and Apple Safari.
- **Operating Systems:** Linux, macOS, and Windows desktop environments, as well as modern mobile browsers on Android and iOS.
- **Input & Navigation:** Keyboard navigation (`Tab`, `Shift+Tab`, `Enter`, `Escape` for modals) and high-contrast / light & dark theme modes.
- **Screen Readers:** Tested/targeted for standard semantic HTML landmarks, labeled form controls, and ARIA attributes compatible with NVDA, JAWS, VoiceOver, and Orca.

## Measures We Take

- Semantic form labels, button titles, and `hidden` state attributes across portal views.
- Clear status indicators with text labels alongside color badges and icons.
- Light and dark mode themes with legible contrast in the shared UI Kit (`web/assets/css/`).
- Automated UI convention checks (`web/bin/smoke.php`) to catch malformed markup and missing attributes.

## Known Limitations

While we continuously improve accessibility, some areas currently have known limitations:

- **Real-time WebRTC & Call-Center Consoles:** Live call-control panels, audio meters, and real-time queue dashboards update dynamically and may not announce every state change cleanly to all screen readers.
- **Complex Data Tables & Diagrams:** Dense CDR/report tables, call-flow charts, and some modal dialogs may require horizontal scrolling or additional keyboard navigation refinements on smaller viewports.
- **Audio & Voicemail Media:** Voicemail recordings and call audio rely on browser audio controls; AI call transcription is available when enabled to provide text alternatives.

## Reporting Accessibility Barriers

If you encounter an accessibility barrier in AiPBX or have suggestions for improvement:

- Open an issue on [GitHub Issues](https://github.com/mahirgul/AiPBX/issues) describing the page/route, browser/assistive technology used, and the barrier you encountered.
- For direct contact with the project maintainer, reach out via [mhrgl.com](https://mhrgl.com).

We review accessibility reports alongside bug fixes and prioritize improvements that unblock daily operator and administrator workflows.
