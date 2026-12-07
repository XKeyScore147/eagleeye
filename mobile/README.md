# EagleEye mobile app (Flutter)

iPhone and Android client for the EagleEye API. It covers signup with separate email and SMS OTP cards, ID details and document upload, the approval status screen, home, the check catalog, dynamic check forms, results with polling, the wallet and activity. Tabs: **Home · Checks · Wallet · Activity**. Profile, security, legal and sign-out are in the top-right menu.

## Run

```bash
flutter pub get
flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/v1   # Android emulator → host machine
flutter run --dart-define=API_BASE_URL=http://localhost:8000/api/v1  # iOS simulator
```

| Define | Default | Purpose |
| --- | --- | --- |
| `API_BASE_URL` | `http://10.0.2.2:8000/api/v1` | Backend API base URL. Use HTTPS for staging and production. |
| `NATIVE_CHECKOUT` | `false` | Reserved flag for in-app Razorpay checkout. While it is off, **Recharge** opens the web portal. |

Plain `http://` is allowed in Android **debug** builds only (`android/app/src/debug/AndroidManifest.xml`). Release builds require HTTPS. iOS allows plain HTTP only to `localhost` and local-network addresses (for development).

## Build for iPhone (macOS)

Needs a Mac with Xcode 26+ (App Store), CocoaPods (`brew install cocoapods`) and Flutter 3.50+.
Run `flutter doctor` and fix anything it lists under Xcode.

1. Signing (once): open `ios/Runner.xcworkspace` in Xcode, select **Runner → Signing & Capabilities**, choose your
   Team (a free Apple ID works for your own phone) and change the bundle identifier `com.eagleeye.eagleeye` to one you own.
2. Plug in the iPhone, tap **Trust**, and turn on **Settings → Privacy & Security → Developer Mode**.
3. Start the backend so the phone can reach it: `php artisan serve --host=0.0.0.0` (find the Mac's IP with
   `ipconfig getifaddr en0`).
4. Run on the phone:

   ```bash
   flutter run --release --dart-define=API_BASE_URL=http://192.168.1.20:8000/api/v1
   ```

   With a free Apple ID, open **Settings → General → VPN & Device Management** on the phone and trust your developer
   profile the first time. Allow **Local Network** when iOS asks.
5. For TestFlight or the App Store (paid Apple Developer account), point at your HTTPS server:

   ```bash
   flutter build ipa --release --dart-define=API_BASE_URL=https://api.example.com/api/v1
   ```

   Upload `build/ios/ipa/*.ipa` with the Transporter app, or open `build/ios/archive/Runner.xcarchive` in Xcode and
   choose **Distribute App**.

Plain HTTP is allowed only to local-network addresses (for development); production must use HTTPS.

## Checks

```bash
flutter analyze
flutter test
```

`test/app_flow_test.dart` drives sign in → balance → validation → run → result against a fake API. It checks that exactly one request is sent, with an `Idempotency-Key`.

## Behaviour notes

- **Billing safety:** each submission gets one `Idempotency-Key`. If the response is lost (network error or timeout), tapping again sends the same key, so the server returns the original run instead of charging twice. Changing any input creates a new key.
- **Polling:** in-progress runs are polled by reference (`GET /runs/{reference}`) only. The app never resubmits a check automatically.
- **Price changes:** if the price changed after the form opened, the server answers `price_changed` and the app asks the user to confirm the new price.
- **Signup progress:** answers are saved on the server step by step. The current step is remembered on the device, so the app reopens where the user left off. When an account is set to **More Information Required**, the app opens at the first requested item.
- **Fonts:** Space Grotesk, Inter and IBM Plex Mono load through `google_fonts`. To ship them offline, bundle the TTF files as assets and set `GoogleFonts.config.allowRuntimeFetching = false`.
- **Branding:** the logo in `lib/screens/auth_screens.dart` (`BrandMark`) is a placeholder. Replace it and the launcher icons with the official assets.
