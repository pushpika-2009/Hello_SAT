#include <WiFi.h>
#include <HTTPClient.h>
#include <TinyGPSPlus.h>
#include <DHT.h>
#include <Wire.h>
#include <Adafruit_BMP280.h>

// Wi-Fi සහ Server සැකසුම්
const char* ssid = "Your wi-fi ssid";
const char* password = "password";
const char* serverUrl = "http://ip/balloon/telemetry.php";

// Pin සහ Sensor සැකසුම්
#define DHTPIN 4
#define DHTTYPE DHT11
#define BUZZER_PIN 5
#define GPS_RX 16
#define GPS_TX 17
#define SDA_PIN 21
#define SCL_PIN 22

// Humidity Alert සීමාවන්
const float HUM_MIN = 40.0;
const float HUM_MAX = 70.0;
const bool BUZZER_TEST_MODE = false;

TinyGPSPlus gps;
HardwareSerial gpsPort(2);
DHT dht(DHTPIN, DHTTYPE);
Adafruit_BMP280 bmp;
bool bmpReady = false;

unsigned long lastPostTime = 0;
const unsigned long postInterval = 5000;

bool buzzerAlertActive = false;
unsigned long lastBeepTime = 0;
bool buzzerState = false;

void connectWiFi() {
  if (WiFi.status() == WL_CONNECTED) return;

  WiFi.mode(WIFI_STA);
  WiFi.setSleep(false);
  Serial.print("Connecting to Wi-Fi: ");
  Serial.println(ssid);
  WiFi.begin(ssid, password);

  unsigned long startAttempt = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - startAttempt < 15000) {
    delay(250);
    yield();
    Serial.print(".");
  }

  if (WiFi.status() == WL_CONNECTED) {
    Serial.println("\nWi-Fi Connected! IP: " + WiFi.localIP().toString());
  } else {
    Serial.println("\nWi-Fi connection failed.");
  }
}

void updateBuzzer() {
  if (!buzzerAlertActive) {
    if (buzzerState) {
      digitalWrite(BUZZER_PIN, LOW);
      buzzerState = false;
    }
    return;
  }

  if (millis() - lastBeepTime >= 500) {
    lastBeepTime = millis();
    buzzerState = !buzzerState;
    digitalWrite(BUZZER_PIN, buzzerState ? HIGH : LOW);
  }
}

void setup() {
  Serial.begin(115200);
  delay(200);

  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(BUZZER_PIN, LOW);

  gpsPort.begin(9600, SERIAL_8N1, GPS_RX, GPS_TX);
  dht.begin();

  Wire.begin(SDA_PIN, SCL_PIN);
  if (bmp.begin(0x76) || bmp.begin(0x77)) {
    bmpReady = true;
    Serial.println("BMP280 initialized!");
  } else {
    bmpReady = false;
    Serial.println("BMP280 not found! Check 3.3V / SDA(21) / SCL(22) / address.");
  }

  connectWiFi();
  Serial.println("--- Balloon Telemetry Ready (GPS + DHT11 + BMP280 + Buzzer) ---");
}

void loop() {
  int count = 0;
  while (gpsPort.available() > 0 && count < 128) {
    gps.encode(gpsPort.read());
    count++;
    yield();
  }

  updateBuzzer();
  delay(5);

  if (millis() - lastPostTime >= postInterval) {
    lastPostTime = millis();

    Serial.println("Reading sensors...");
    float hum = dht.readHumidity();
    delay(50);
    float temp = dht.readTemperature();

    float pressureHpa = -1.0;
    float bmpTemp = -999.0;
    float bmpAlt = -999.0;

    if (bmpReady) {
      pressureHpa = bmp.readPressure() / 100.0F; // Pa -> hPa
      bmpTemp = bmp.readTemperature();
      bmpAlt = bmp.readAltitude(1013.25);
    }

    bool hasFix = gps.location.isValid();
    double lat = hasFix ? gps.location.lat() : 0.0;
    double lng = hasFix ? gps.location.lng() : 0.0;
    double alt = hasFix ? gps.altitude.meters() : 0.0;

    float safeTemp = isnan(temp) ? -999.0 : temp;
    float safeHum = isnan(hum) ? -999.0 : hum;

    if (BUZZER_TEST_MODE) {
      buzzerAlertActive = true;
    } else if (safeHum >= 0.0 && safeHum <= 100.0 && (safeHum < HUM_MIN || safeHum > HUM_MAX)) {
      buzzerAlertActive = true;
    } else {
      buzzerAlertActive = false;
    }

    String jsonPayload = "{";
    jsonPayload += "\"sat_id\":\"SAT_01\",";
    jsonPayload += "\"gps_fix\":" + String(hasFix ? "true" : "false") + ",";
    jsonPayload += "\"latitude\":" + String(lat, 6) + ",";
    jsonPayload += "\"longitude\":" + String(lng, 6) + ",";
    jsonPayload += "\"altitude_m\":" + String(alt, 2) + ",";
    jsonPayload += "\"temperature_c\":" + String(safeTemp, 2) + ",";
    jsonPayload += "\"humidity_pct\":" + String(safeHum, 2) + ",";
    jsonPayload += "\"pressure_hpa\":" + String(pressureHpa, 2) + ",";
    jsonPayload += "\"bmp_temp_c\":" + String(bmpTemp, 2) + ",";
    jsonPayload += "\"bmp_alt_m\":" + String(bmpAlt, 2) + ",";
    jsonPayload += "\"buzzer_alert\":" + String(buzzerAlertActive ? "true" : "false");
    jsonPayload += "}";

    Serial.println("Payload: " + jsonPayload);

    if (WiFi.status() != WL_CONNECTED) {
      connectWiFi();
    }

    if (WiFi.status() == WL_CONNECTED) {
      HTTPClient http;
      http.begin(serverUrl);
      http.addHeader("Content-Type", "application/json");
      http.setTimeout(5000);

      int httpResponseCode = http.POST(jsonPayload);
      Serial.print("HTTP Response Code: ");
      Serial.println(httpResponseCode);
      http.end();
    }
  }
}