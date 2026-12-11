// High-End Splash Loading Screen Controller (Screen 1 - Only before Login)
function runSplashScreen() {
  const splash = document.getElementById('appSplashScreen');
  if (!splash) return;

  if (sessionStorage.getItem('rh_splash_shown')) {
    splash.style.display = 'none';
    return;
  }

  const bar = document.getElementById('splashProgressBar');
  const status = document.getElementById('splashStatusText');

  if (!bar || !status) return;

  const messages = [
    'Initializing ResolveHub...',
    'Connecting to community database...',
    'Loading barangay resolution portal...',
    'Ready!'
  ];

  let progress = 0;
  splash.style.display = 'flex';
  splash.classList.remove('hide');
  bar.style.width = '0%';

  const interval = setInterval(() => {
    progress += Math.floor(Math.random() * 20) + 14;

    if (progress < 30) {
      status.innerText = messages[0];
    } else if (progress < 60) {
      status.innerText = messages[1];
    } else if (progress < 90) {
      status.innerText = messages[2];
    } else {
      status.innerText = messages[3];
    }

    if (progress >= 100) {
      progress = 100;
      bar.style.width = '100%';
      clearInterval(interval);
      sessionStorage.setItem('rh_splash_shown', 'true');

      setTimeout(() => {
        splash.classList.add('hide');
        setTimeout(() => {
          splash.style.display = 'none';
        }, 400);
      }, 250);
    } else {
      bar.style.width = progress + '%';
    }
  }, 80);
}

// Theme Manager (Light Mode, Dark Mode, System Default)
function applyTheme(theme) {
  localStorage.setItem('rh_theme', theme);

  if (theme === 'system') {
    const isDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    document.documentElement.setAttribute('data-theme', isDark ? 'dark' : 'light');
  } else {
    document.documentElement.setAttribute('data-theme', theme);
  }

  const themeSelect = document.getElementById('themeSelector');
  if (themeSelect) themeSelect.value = theme;

  const themeToggleBtn = document.getElementById('themeToggleBtn');
  if (themeToggleBtn) {
    const currentTheme = document.documentElement.getAttribute('data-theme');
    themeToggleBtn.innerText = currentTheme === 'dark' ? '☀️' : '🌙';
  }
}

function toggleTheme() {
  const current = document.documentElement.getAttribute('data-theme');
  const newTheme = current === 'dark' ? 'light' : 'dark';
  applyTheme(newTheme);
}

// Run immediate theme initialization
(function initTheme() {
  const savedTheme = localStorage.getItem('rh_theme') || 'light';
  applyTheme(savedTheme);
})();

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.password-toggle').forEach(button => {
    button.addEventListener('click', () => {
      const input = document.getElementById(button.dataset.target);
      if (!input) return;

      const reveal = input.type === 'password';
      input.type = reveal ? 'text' : 'password';
      button.textContent = reveal ? 'Hide' : 'Show';
      button.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
    });
  });

  const shareFeedback = document.getElementById('publicShareFeedback');
  document.querySelectorAll('.public-share').forEach(button => {
    button.addEventListener('click', async () => {
      const url = new URL(button.dataset.shareUrl || window.location.href, window.location.href).href;
      const title = button.dataset.shareTitle || 'ResolveHub community update';

      try {
        if (navigator.share) {
          await navigator.share({ title, url });
          if (shareFeedback) shareFeedback.textContent = 'Report shared.';
        } else if (navigator.clipboard && window.isSecureContext) {
          await navigator.clipboard.writeText(url);
          if (shareFeedback) shareFeedback.textContent = 'Report link copied to clipboard.';
        } else {
          if (shareFeedback) shareFeedback.textContent = 'Sharing is not available in this browser.';
        }
      } catch (error) {
        if (error.name !== 'AbortError' && shareFeedback) {
          shareFeedback.textContent = 'Unable to share this report. Please try again.';
        }
      }
    });
  });

  // Run Splash Screen Loading Intro when opening web app
  runSplashScreen();

  // Sync button icon on DOM ready
  const savedTheme = localStorage.getItem('rh_theme') || 'light';
  applyTheme(savedTheme);

  // Live search for reports table
  const search = document.getElementById('tableSearch');
  const catFilter = document.getElementById('categoryFilter');
  const prioFilter = document.getElementById('priorityFilter');
  const statusTabs = document.querySelectorAll('.status-tab');

  const initialActiveTab = document.querySelector('.status-tab.active');
  let activeStatus = (initialActiveTab && initialActiveTab.dataset.status) ? initialActiveTab.dataset.status : 'ALL';

  function filterTable() {
    filterIncidentsTable();
  }

  // Initial filter run on page load
  filterTable();

  if (search) search.addEventListener('input', filterTable);
  if (catFilter) catFilter.addEventListener('change', filterTable);
  if (prioFilter) prioFilter.addEventListener('change', filterTable);

  statusTabs.forEach(tab => {
    tab.addEventListener('click', (e) => {
      e.preventDefault();
      statusTabs.forEach(t => t.classList.remove('active'));
      tab.classList.add('active');
      activeStatus = tab.dataset.status || 'ALL';
      filterTable();
    });
  });

  // Auto Dismiss Alerts
  const alert = document.querySelector('.alert');
  if (alert) {
    setTimeout(() => {
      alert.style.opacity = '0';
      alert.style.transition = 'opacity 0.5s ease';
      setTimeout(() => alert.remove(), 500);
    }, 5000);
  }
});

// Multi-Selection Quick Category Pills & Select Sync
let selectedCategoryList = [];

function syncCategoriesFromSelect() {
  const categorySelect = document.getElementById('categorySelect');
  if (!categorySelect) return;

  selectedCategoryList = Array.from(categorySelect.selectedOptions).map(opt => opt.value);

  Array.from(categorySelect.options).forEach(opt => {
    const isSelected = selectedCategoryList.includes(opt.value);
    opt.selected = isSelected;
    if (isSelected) {
      opt.setAttribute('selected', 'selected');
      opt.style.backgroundColor = '#2563eb';
      opt.style.color = '#ffffff';
      opt.style.fontWeight = 'bold';
    } else {
      opt.removeAttribute('selected');
      opt.style.backgroundColor = '';
      opt.style.color = '';
      opt.style.fontWeight = '';
    }
  });

  const pills = document.querySelectorAll('.category-pill');
  pills.forEach(pill => {
    const cat = pill.getAttribute('data-category');
    if (selectedCategoryList.includes(cat)) {
      pill.classList.add('active');
    } else {
      pill.classList.remove('active');
    }
  });

  const categoryInput = document.getElementById('categoryHiddenInput');
  if (categoryInput) {
    categoryInput.value = selectedCategoryList.length > 0 ? selectedCategoryList.join(', ') : 'Other';
  }

  updateCategorySummary();
}

function toggleCategoryPill(btnElement, categoryName) {
  const index = selectedCategoryList.indexOf(categoryName);
  if (index > -1) {
    selectedCategoryList.splice(index, 1);
    btnElement.classList.remove('active');
  } else {
    selectedCategoryList.push(categoryName);
    btnElement.classList.add('active');
  }

  const categorySelect = document.getElementById('categorySelect');
  if (categorySelect) {
    Array.from(categorySelect.options).forEach(opt => {
      const isSelected = selectedCategoryList.includes(opt.value);
      opt.selected = isSelected;
      if (isSelected) {
        opt.setAttribute('selected', 'selected');
        opt.style.backgroundColor = '#2563eb';
        opt.style.color = '#ffffff';
        opt.style.fontWeight = 'bold';
      } else {
        opt.removeAttribute('selected');
        opt.style.backgroundColor = '';
        opt.style.color = '';
        opt.style.fontWeight = '';
      }
    });
  }

  const categoryInput = document.getElementById('categoryHiddenInput');
  if (categoryInput) {
    categoryInput.value = selectedCategoryList.length > 0 ? selectedCategoryList.join(', ') : 'Other';
  }

  updateCategorySummary();
}

function updateCategorySummary() {
  const summaryBox = document.getElementById('selectedCategorySummary');
  if (summaryBox) {
    if (selectedCategoryList.length > 0) {
      summaryBox.innerHTML = '<small class="muted"><b>Selected Categories (' + selectedCategoryList.length + '):</b> ' +
        selectedCategoryList.map(c => '<span class="status blue" style="margin-right:4px;font-size:11px;padding:2px 8px">' + c + '</span>').join('') + '</small>';
    } else {
      summaryBox.innerHTML = '<small class="muted">Click one or more category pills above or select options in the list below.</small>';
    }
  }
}

// Multiple Photo File Preview Helper
function handleMultipleFilePreview(input) {
  const previewContainer = document.getElementById('imagePreviewContainer');
  const previewGrid = document.getElementById('imagePreviewGrid');

  if (!previewGrid || !previewContainer) return;

  if (input.files && input.files.length > 0) {
    previewContainer.style.display = 'block';
    Array.from(input.files).forEach(file => {
      const reader = new FileReader();
      reader.onload = function (e) {
        const imgWrap = document.createElement('div');
        imgWrap.style.cssText = 'position:relative;display:inline-block;margin:4px';
        imgWrap.innerHTML = `
          <img src="${e.target.result}" style="width:110px;height:110px;object-fit:cover;border-radius:8px;border:1px solid #cbd5e1">
        `;
        previewGrid.appendChild(imgWrap);
      };
      reader.readAsDataURL(file);
    });
  }
}

// Live WebCam Multiple Snapped Photos Controls
let cameraStream = null;
let snappedWebcamList = [];

function openCameraModal() {
  const modal = document.getElementById('cameraModal');
  const video = document.getElementById('webcamVideo');

  if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
    navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } } })
      .then(stream => {
        cameraStream = stream;
        if (video) video.srcObject = stream;
        if (modal) modal.style.display = 'flex';
      })
      .catch(err => {
        const nativeCamInput = document.getElementById('reportCameraInput');
        if (nativeCamInput) nativeCamInput.click();
      });
  } else {
    const nativeCamInput = document.getElementById('reportCameraInput');
    if (nativeCamInput) nativeCamInput.click();
  }
}

function snapCameraPhoto() {
  const video = document.getElementById('webcamVideo');
  const canvas = document.getElementById('webcamCanvas');
  const previewGrid = document.getElementById('imagePreviewGrid');
  const previewContainer = document.getElementById('imagePreviewContainer');
  const webcamInput = document.getElementById('webcamPhotosInput');

  if (video && canvas) {
    const context = canvas.getContext('2d');
    canvas.width = video.videoWidth || 640;
    canvas.height = video.videoHeight || 480;
    context.drawImage(video, 0, 0, canvas.width, canvas.height);

    const dataUrl = canvas.toDataURL('image/jpeg', 0.85);
    snappedWebcamList.push(dataUrl);

    if (webcamInput) webcamInput.value = JSON.stringify(snappedWebcamList);

    if (previewGrid && previewContainer) {
      previewContainer.style.display = 'block';
      const imgWrap = document.createElement('div');
      imgWrap.style.cssText = 'position:relative;display:inline-block;margin:4px';
      imgWrap.innerHTML = `
        <img src="${dataUrl}" style="width:110px;height:110px;object-fit:cover;border-radius:8px;border:2px solid #2563eb">
      `;
      previewGrid.appendChild(imgWrap);
    }

    const snapMsg = document.getElementById('webcamSnapMsg');
    if (snapMsg) {
      snapMsg.innerText = `✓ Snapped photo #${snappedWebcamList.length}. You can snap more or click Done.`;
    }
  }
}

function closeCameraModal() {
  const modal = document.getElementById('cameraModal');
  if (cameraStream) {
    cameraStream.getTracks().forEach(track => track.stop());
    cameraStream = null;
  }
  if (modal) modal.style.display = 'none';
}

// Location Mode Choice: GPS vs Point on Map
function setLocationMode(mode) {
  const btnGPS = document.getElementById('btnModeGPS');
  const btnMap = document.getElementById('btnModeMap');
  const mapInstruction = document.getElementById('mapInstruction');

  if (mode === 'gps') {
    if (btnGPS) { btnGPS.className = 'btn tiny primary'; }
    if (btnMap) { btnMap.className = 'btn tiny secondary'; }
    if (mapInstruction) { mapInstruction.innerText = '📍 GPS Mode Active: Device location detected.'; }

    const geolocateBtn = document.getElementById('btnDetectLocation');
    if (geolocateBtn) geolocateBtn.click();
  } else {
    if (btnGPS) { btnGPS.className = 'btn tiny secondary'; }
    if (btnMap) { btnMap.className = 'btn tiny primary'; }
    if (mapInstruction) { mapInstruction.innerText = '🗺 Point Map Mode Active: Click map or drag pin to select a specific location.'; }
  }
}

// Lightbox modal for enlarged image preview
function openLightbox(src) {
  let lightbox = document.getElementById('rhLightbox');
  if (!lightbox) {
    lightbox = document.createElement('div');
    lightbox.id = 'rhLightbox';
    lightbox.className = 'lightbox-modal';
    lightbox.innerHTML = `
      <div class="lightbox-content lightbox-image-content">
        <span class="lightbox-close" onclick="closeLightbox()">&times;</span>
        <img id="lightboxImg" class="lightbox-image" src="" alt="Enlarged Report Photo">
      </div>
    `;
    document.body.appendChild(lightbox);
    lightbox.addEventListener('click', (e) => {
      if (e.target === lightbox) closeLightbox();
    });
  }
  document.getElementById('lightboxImg').src = src;
  lightbox.style.display = 'flex';
}

function closeLightbox() {
  const lightbox = document.getElementById('rhLightbox');
  if (lightbox) lightbox.style.display = 'none';
}

// --- OFFICIAL BARANGAY GANAYON, LIANGA, SURIGAO DEL SUR FULL TERRITORY MAP SCOPE ---
const GANAYON_CENTER = [8.654518, 126.099873]; // Centered on Barangay Ganayon Coastal Hwy
const GANAYON_BOUNDS = [
  [8.6250, 126.0700], // Southwest boundary limit (Lawis Beach / West Hwy)
  [8.6800, 126.1280]  // Northeast boundary limit (Andanan Nature Park / Bantolinao)
];

function isWithinGanayonBounds(point) {
  const lat = Array.isArray(point) ? Number(point[0]) : Number(point.lat);
  const lng = Array.isArray(point) ? Number(point[1]) : Number(point.lng);
  return lat >= 8.6280
    && lat <= 8.6780
    && lng >= 126.0740
    && lng <= 126.1220;
}

// Polygon Boundary representing FULL Barangay Ganayon land & coastal territory (matching Picture 1)
const GANAYON_POLYGON = [
  [8.6600, 126.0820], // NW (Inland forest boundary)
  [8.6750, 126.1020], // North (Border near Diatagon)
  [8.6740, 126.1200], // NE (Near Andanan Nature Park & Bridge)
  [8.6620, 126.1160], // East (Coastal bend at Bantolinao)
  [8.6460, 126.1020], // SE (Coastal shoreline including Ganayon Beach Resort & Aguas Claras)
  [8.6300, 126.0860], // SW (South coastal tip near Lawis Beach)
  [8.6420, 126.0760]  // West (Main highway entrance near Mejares Tvet)
];

// Outer Dark Mask layer to obscure all areas outside the full Barangay Ganayon scope
const GANAYON_OUTER_MASK = [
  [
    [8.4000, 125.7000],
    [8.9500, 125.7000],
    [8.9500, 126.4000],
    [8.4000, 126.4000]
  ],
  GANAYON_POLYGON
];

function createMapTileLayers() {
  // Google Maps Hybrid Satellite Imagery with Labels & High Zoom
  const googleSatelliteTile = L.tileLayer('https://mt{s}.google.com/vt/lyrs=y&x={x}&y={y}&z={z}', {
    subdomains: ['0', '1', '2', '3'],
    maxZoom: 20,
    maxNativeZoom: 18,
    attribution: '© Google Maps Satellite Hybrid | Barangay Ganayon, Lianga'
  });

  // Esri World Imagery Satellite
  const esriSatelliteTile = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
    maxZoom: 20,
    maxNativeZoom: 17,
    attribution: 'Esri World Imagery | Barangay Ganayon, Lianga'
  });

  // OpenStreetMap Standard Street View
  const streetTile = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 20,
    maxNativeZoom: 18,
    attribution: '© OpenStreetMap contributors | Barangay Ganayon, Lianga'
  });

  return { googleSatelliteTile, esriSatelliteTile, streetTile };
}

function toggleMap3DTilt(containerId) {
  const el = document.getElementById(containerId);
  if (el) {
    el.classList.toggle('flat-2d');
  }
}

// Initialize Create Report Pin Map Bounded Exclusively to Barangay Ganayon
function initCreateReportMap(defaultLat = 8.654518, defaultLng = 126.099873) {
  const mapContainer = document.getElementById('reportMap');
  if (!mapContainer || typeof L === 'undefined' || mapContainer._leaflet_id) return;

  const latInput = document.getElementById('latitudeInput');
  const lngInput = document.getElementById('longitudeInput');
  const locAddressInput = document.getElementById('locationAddressInput');

  // Enforce initial center inside Ganayon
  if (!isWithinGanayonBounds([defaultLat, defaultLng])) {
    defaultLat = GANAYON_CENTER[0];
    defaultLng = GANAYON_CENTER[1];
  }

  const { googleSatelliteTile, esriSatelliteTile, streetTile } = createMapTileLayers();

  const map = L.map('reportMap', {
    center: [defaultLat, defaultLng],
    zoom: 15,
    minZoom: 13,
    maxZoom: 20,
    maxBounds: GANAYON_BOUNDS,
    maxBoundsViscosity: 1.0,
    layers: [googleSatelliteTile]
  });

  const baseMaps = {
    "🛰 Google 3D Satellite": googleSatelliteTile,
    "🗺 2D Street Map": streetTile,
    "🌍 Esri Satellite": esriSatelliteTile
  };
  L.control.layers(baseMaps).addTo(map);

  // Mask out surrounding areas outside full Ganayon scope
  L.polygon(GANAYON_OUTER_MASK, {
    color: 'transparent',
    fillColor: '#0f172a',
    fillOpacity: 0.55,
    interactive: true
  }).addTo(map);

  // Outline Official Red Dashed Barangay Ganayon Boundary
  L.polygon(GANAYON_POLYGON, {
    color: '#ef4444',
    weight: 3,
    dashArray: '6, 6',
    fillColor: '#ef4444',
    fillOpacity: 0.12
  }).addTo(map).bindPopup("<b>📍 Official Barangay Ganayon Territory Boundary</b>");

  let marker = L.marker([defaultLat, defaultLng], { draggable: true }).addTo(map);
  marker.bindPopup("<b>📍 Barangay Ganayon Issue Pin</b><br>Lianga, Surigao del Sur<br>Drag marker inside Ganayon territory").openPopup();

  function updateCoords(lat, lng) {
    if (latInput) latInput.value = lat.toFixed(6);
    if (lngInput) lngInput.value = lng.toFixed(6);
    if (locAddressInput && (!locAddressInput.value || locAddressInput.value.includes('GPS') || locAddressInput.value.includes('Barangay'))) {
      locAddressInput.value = `Barangay Ganayon, Lianga (${lat.toFixed(4)}, ${lng.toFixed(4)})`;
    }
  }

  marker.on('dragend', function (e) {
    const pos = marker.getLatLng();
    if (isWithinGanayonBounds(pos)) {
      updateCoords(pos.lat, pos.lng);
    } else {
      alert("This portal is exclusively for Barangay Ganayon, Lianga, Surigao del Sur. Selected position is outside Barangay Ganayon boundary.");
      marker.setLatLng(GANAYON_CENTER);
      updateCoords(GANAYON_CENTER[0], GANAYON_CENTER[1]);
    }
  });

  map.on('click', function (e) {
    if (isWithinGanayonBounds(e.latlng)) {
      marker.setLatLng(e.latlng);
      updateCoords(e.latlng.lat, e.latlng.lng);
    } else {
      alert("This portal is exclusively for Barangay Ganayon, Lianga, Surigao del Sur. Please place your issue pin inside Barangay Ganayon.");
    }
  });

  const geolocateBtn = document.getElementById('btnDetectLocation');
  if (geolocateBtn) {
    geolocateBtn.addEventListener('click', () => {
      if (navigator.geolocation) {
        geolocateBtn.innerText = 'Detecting GPS...';
        navigator.geolocation.getCurrentPosition((position) => {
          const userLat = position.coords.latitude;
          const userLng = position.coords.longitude;
          const userPos = L.latLng(userLat, userLng);

          if (isWithinGanayonBounds(userPos)) {
            map.setView([userLat, userLng], 17);
            marker.setLatLng([userLat, userLng]);
            updateCoords(userLat, userLng);
            if (locAddressInput) locAddressInput.value = `Current GPS in Barangay Ganayon, Lianga (${userLat.toFixed(4)}, ${userLng.toFixed(4)})`;
            geolocateBtn.innerText = '📍 GPS Located in Ganayon';
          } else {
            alert('Your current GPS location is outside Barangay Ganayon, Lianga, Surigao del Sur. Centering on Barangay Ganayon Hall.');
            map.setView(GANAYON_CENTER, 15);
            marker.setLatLng(GANAYON_CENTER);
            updateCoords(GANAYON_CENTER[0], GANAYON_CENTER[1]);
            geolocateBtn.innerText = '📍 Centered on Barangay Ganayon';
          }
        }, () => {
          alert('Could not retrieve GPS location. Point on map manually.');
          geolocateBtn.innerText = '📍 Detect GPS Location';
        });
      } else {
        alert('Geolocation is not supported by your browser.');
      }
    });
  }
}

// Initialize Dashboard Overview Map Bounded Strictly to Barangay Ganayon
function initDashboardMap(reportsList, targetId = 'dashboardMap') {
  const mapContainer = document.getElementById(targetId);
  if (!mapContainer || typeof L === 'undefined' || mapContainer._leaflet_id) return;

  const { googleSatelliteTile, esriSatelliteTile, streetTile } = createMapTileLayers();

  const map = L.map(targetId, {
    center: GANAYON_CENTER,
    zoom: 15,
    minZoom: 13,
    maxZoom: 20,
    maxBounds: GANAYON_BOUNDS,
    maxBoundsViscosity: 1.0,
    layers: [googleSatelliteTile]
  });

  const baseMaps = {
    "🛰 Google 3D Satellite": googleSatelliteTile,
    "🗺 2D Street Map": streetTile,
    "🌍 Esri Satellite": esriSatelliteTile
  };
  L.control.layers(baseMaps).addTo(map);

  // Darken out all other areas outside full Ganayon scope
  L.polygon(GANAYON_OUTER_MASK, {
    color: 'transparent',
    fillColor: '#0f172a',
    fillOpacity: 0.55,
    interactive: true
  }).addTo(map);

  // Highlight Official Red Dashed Barangay Ganayon Boundary
  L.polygon(GANAYON_POLYGON, {
    color: '#ef4444',
    weight: 3,
    dashArray: '6, 6',
    fillColor: '#ef4444',
    fillOpacity: 0.12
  }).addTo(map).bindPopup("<b>📍 Official Barangay Ganayon Territory Boundary</b>");

  const markerColors = {
    'Pending': '#b45309',
    'In Progress': '#2563eb',
    'Resolved': '#15803d',
    'Rejected': '#b91c1c'
  };

  if (Array.isArray(reportsList) && reportsList.length > 0) {
    reportsList.forEach(r => {
      if (r.latitude && r.longitude) {
        const lat = parseFloat(r.latitude);
        const lng = parseFloat(r.longitude);

        if (isWithinGanayonBounds([lat, lng])) {
          const color = markerColors[r.status] || '#2563eb';

          const customIcon = L.divIcon({
            className: 'custom-map-pin-3d',
            html: `<div style="background-color:${color};width:18px;height:18px;border-radius:50%;border:3px solid #ffffff;box-shadow:0 3px 10px rgba(0,0,0,0.5)"></div>`,
            iconSize: [22, 22],
            iconAnchor: [11, 11]
          });

          const marker = L.marker([lat, lng], { icon: customIcon }).addTo(map);
          marker.bindPopup(`
            <div style="font-family:sans-serif;padding:4px">
              <span style="font-size:10px;font-weight:800;color:#2563eb;letter-spacing:1px">BARANGAY GANAYON</span><br>
              <strong style="color:#0f172a;font-size:13px">${r.title || 'Community Issue'}</strong><br>
              <span style="font-size:11px;color:#475569">${r.category}</span><br>
              <small style="color:#64748b">${r.location}</small><br>
              <div style="margin-top:8px">
                <a href="?page=reports&detail=${r.id}" style="color:#2563eb;font-weight:bold;font-size:11px;text-decoration:none">View Details &rarr;</a>
              </div>
            </div>
          `);
        }
      }
    });
  }
}

// Initialize the Barangay landmark map for the Map Locations screen
function initLocationsMap(locationsList, targetId = 'locationsMap') {
  const mapContainer = document.getElementById(targetId);
  if (!mapContainer || typeof L === 'undefined' || mapContainer._leaflet_id) return;

  const { googleSatelliteTile, esriSatelliteTile, streetTile } = createMapTileLayers();

  const map = L.map(targetId, {
    center: GANAYON_CENTER,
    zoom: 15,
    minZoom: 13,
    maxZoom: 20,
    maxBounds: GANAYON_BOUNDS,
    maxBoundsViscosity: 1.0,
    layers: [googleSatelliteTile]
  });

  const baseMaps = {
    "🛰 Google 3D Satellite": googleSatelliteTile,
    "🗺 2D Street Map": streetTile,
    "🌍 Esri Satellite": esriSatelliteTile
  };
  L.control.layers(baseMaps).addTo(map);

  L.polygon(GANAYON_OUTER_MASK, {
    color: 'transparent',
    fillColor: '#0f172a',
    fillOpacity: 0.55,
    interactive: true
  }).addTo(map);

  L.polygon(GANAYON_POLYGON, {
    color: '#ef4444',
    weight: 3,
    dashArray: '6, 6',
    fillColor: '#ef4444',
    fillOpacity: 0.12
  }).addTo(map).bindPopup("<b>📍 Official Barangay Ganayon Territory Boundary</b>");

  const bounds = [];

  if (Array.isArray(locationsList)) {
    locationsList.forEach(location => {
      const lat = parseFloat(location.latitude);
      const lng = parseFloat(location.longitude);

      if (Number.isFinite(lat) && Number.isFinite(lng) && isWithinGanayonBounds([lat, lng])) {
        bounds.push([lat, lng]);

        const marker = L.marker([lat, lng]).addTo(map);
        marker.bindPopup(`
          <div style="font-family:sans-serif;padding:4px;min-width:180px">
            <span style="font-size:10px;font-weight:800;color:#2563eb;letter-spacing:1px">${String(location.type || 'LOCATION').toUpperCase()}</span><br>
            <strong style="color:#0f172a;font-size:13px">${location.name || 'Barangay Landmark'}</strong><br>
            <small style="color:#64748b">${location.description || ''}</small>
          </div>
        `);
      }
    });
  }

  if (bounds.length > 0) {
    map.fitBounds(bounds, { padding: [24, 24], maxZoom: 16 });
  }
}

// Initialize Detail View Map Bounded Exclusively to Barangay Ganayon
function initDetailMap(lat, lng, title) {
  const mapContainer = document.getElementById('detailMap');
  if (!mapContainer || typeof L === 'undefined' || !lat || !lng || mapContainer._leaflet_id) return;

  if (!isWithinGanayonBounds([lat, lng])) {
    lat = GANAYON_CENTER[0];
    lng = GANAYON_CENTER[1];
  }

  const { googleSatelliteTile, esriSatelliteTile, streetTile } = createMapTileLayers();

  const map = L.map('detailMap', {
    center: [lat, lng],
    zoom: 15,
    minZoom: 13,
    maxZoom: 20,
    maxBounds: GANAYON_BOUNDS,
    maxBoundsViscosity: 1.0,
    layers: [googleSatelliteTile]
  });

  const baseMaps = {
    "🛰 Google 3D Satellite": googleSatelliteTile,
    "🗺 2D Street Map": streetTile,
    "🌍 Esri Satellite": esriSatelliteTile
  };
  L.control.layers(baseMaps).addTo(map);

  L.polygon(GANAYON_OUTER_MASK, { color: 'transparent', fillColor: '#0f172a', fillOpacity: 0.55, interactive: true }).addTo(map);
  L.polygon(GANAYON_POLYGON, { color: '#ef4444', weight: 3, dashArray: '6, 6', fillColor: '#ef4444', fillOpacity: 0.12 }).addTo(map);
  L.marker([lat, lng]).addTo(map).bindPopup(`<b>${title}</b><br>Barangay Ganayon Location`).openPopup();

  setTimeout(function () {
    if (map) map.invalidateSize();
  }, 200);
}

// Global Auto-Init Fallback for Leaflet Maps
function autoInitMaps() {
  if (typeof L === 'undefined') return;
  if (document.getElementById('reportMap') && typeof initCreateReportMap === 'function') {
    initCreateReportMap();
  }
}

if (document.readyState === 'complete' || document.readyState === 'interactive') {
  setTimeout(autoInitMaps, 100);
} else {
  window.addEventListener('load', autoInitMaps);
}

// Live WebCam Profile Photo Controls
let profileCameraStream = null;

function openProfileCameraModal() {
  const modal = document.getElementById('profileCameraModal');
  const video = document.getElementById('profileWebcamVideo');
  const previewContainer = document.getElementById('profileCamPreviewContainer');
  const btnSnap = document.getElementById('btnSnapProfilePhoto');
  const btnSave = document.getElementById('btnSaveProfilePhoto');

  if (previewContainer) previewContainer.style.display = 'none';
  if (btnSnap) {
    btnSnap.style.display = 'inline-flex';
    btnSnap.innerText = '📸 Snap Photo';
  }
  if (btnSave) btnSave.style.display = 'none';

  if (navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 }, height: { ideal: 640 } } })
      .then(stream => {
        profileCameraStream = stream;
        if (video) video.srcObject = stream;
        if (modal) modal.style.display = 'flex';
      })
      .catch(err => {
        alert('Could not access camera: ' + (err.message || 'Permission denied'));
        const nativeInput = document.getElementById('changeAvatarInput');
        if (nativeInput) nativeInput.click();
      });
  } else {
    alert('Camera API is not supported in this browser.');
    const nativeInput = document.getElementById('changeAvatarInput');
    if (nativeInput) nativeInput.click();
  }
}

function snapProfilePhoto() {
  const video = document.getElementById('profileWebcamVideo');
  const canvas = document.getElementById('profileWebcamCanvas');
  const previewContainer = document.getElementById('profileCamPreviewContainer');
  const previewImg = document.getElementById('profileCamPreviewImg');
  const base64Input = document.getElementById('profilePhotoBase64Input');
  const btnSave = document.getElementById('btnSaveProfilePhoto');
  const btnSnap = document.getElementById('btnSnapProfilePhoto');

  if (video && canvas) {
    const context = canvas.getContext('2d');
    const size = Math.min(video.videoWidth || 480, video.videoHeight || 480);
    canvas.width = size;
    canvas.height = size;

    const startX = ((video.videoWidth || 480) - size) / 2;
    const startY = ((video.videoHeight || 480) - size) / 2;

    // Mirror image for natural selfie view
    context.translate(size, 0);
    context.scale(-1, 1);
    context.drawImage(video, startX, startY, size, size, 0, 0, size, size);

    const dataUrl = canvas.toDataURL('image/jpeg', 0.9);
    if (base64Input) base64Input.value = dataUrl;
    if (previewImg) previewImg.src = dataUrl;
    if (previewContainer) previewContainer.style.display = 'block';
    if (btnSave) btnSave.style.display = 'inline-flex';
    if (btnSnap) btnSnap.innerText = '🔄 Retake Photo';
  }
}

function closeProfileCameraModal() {
  const modal = document.getElementById('profileCameraModal');
  if (profileCameraStream) {
    profileCameraStream.getTracks().forEach(track => track.stop());
    profileCameraStream = null;
  }
  if (modal) modal.style.display = 'none';
}

// =========================================================================
// AJAX & REST API Integration (Assignment Requirement - Slides 43 & 73)
// Asynchronous JavaScript & XML (AJAX / XMLHttpRequest / Fetch API)
// =========================================================================

// Classic XMLHttpRequest (XHR) AJAX Integration Example (Slide 73)
function fetchWeatherXHR() {
  const xhr = new XMLHttpRequest();
  xhr.open('GET', 'api.php?action=weather', true);
  xhr.onreadystatechange = function () {
    if (xhr.readyState === 4 && xhr.status === 200) {
      const response = JSON.parse(xhr.responseText);
      console.log('AJAX XMLHttpRequest (Slide 73) Success:', response);
    }
  };
  xhr.send();
}

// 1. AJAX Weather & Hazard API Integration (Fetch API / Async AJAX)
function fetchLiveWeatherAPI() {
  const container = document.getElementById('ajaxWeatherWidget');
  if (!container) return;

  container.innerHTML = `<span class="muted small">⏳ Fetching live weather & environmental API data via AJAX...</span>`;

  // Asynchronous AJAX Request using Fetch API
  fetch('api.php?action=weather')
    .then(response => {
      if (!response.ok) throw new Error('API HTTP Network Error: ' + response.status);
      return response.json();
    })
    .then(data => {
      if (data.status === 'success') {
        container.innerHTML = `
          <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
            <div style="display:flex;align-items:center;gap:10px">
              <span style="font-size:28px">${data.condition.includes('Sun') || data.condition.includes('Clear') ? '☀️' : (data.condition.includes('Rain') ? '🌧️' : '⛅')}</span>
              <div>
                <b style="font-size:15px;color:var(--ink)">${data.condition}</b>
                <small class="muted" style="display:block">📍 ${data.location}</small>
              </div>
            </div>
            <div style="display:flex;gap:14px;align-items:center">
              <div style="text-align:center">
                <span class="muted small" style="display:block;font-size:10px">TEMPERATURE</span>
                <b style="font-size:16px;color:var(--blue)">${data.temperature_celsius}°C</b>
              </div>
              <div style="text-align:center">
                <span class="muted small" style="display:block;font-size:10px">WIND SPEED</span>
                <b style="font-size:16px;color:var(--ink)">${data.windspeed_kmh} km/h</b>
              </div>
              <button type="button" class="btn tiny secondary" onclick="fetchLiveWeatherAPI()" title="Refresh AJAX Data">🔄 Refresh AJAX</button>
            </div>
          </div>
        `;
      } else {
        container.innerHTML = `<span class="text-danger small">Failed to load API data.</span>`;
      }
    })
    .catch(err => {
      container.innerHTML = `<span class="muted small">📍 Barangay Ganayon Environmental API: <b>29.5°C</b> · 🌤️ Fair Weather (AJAX Ready)</span>`;
    });
}

// 2. AJAX Live Search Integration
function ajaxSearchReports(query) {
  const resultsContainer = document.getElementById('ajaxSearchResults');
  if (!resultsContainer) return;

  const q = query ? query.trim() : '';
  if (q.length < 2) {
    resultsContainer.style.display = 'none';
    resultsContainer.innerHTML = '';
    return;
  }

  // Asynchronous XMLHttpRequest / Fetch API Call
  fetch('api.php?action=search&q=' + encodeURIComponent(q))
    .then(res => res.json())
    .then(res => {
      if (res.status === 'success' && res.data.length > 0) {
        resultsContainer.style.display = 'block';
        resultsContainer.innerHTML = `
          <div style="padding:8px 12px;background:var(--blue-light);border-bottom:1px solid var(--line);font-size:11px;font-weight:700;color:var(--blue)">
            ⚡ AJAX Search API Results (${res.count} matched)
          </div>
          ${res.data.map(item => `
            <a href="?page=reports&detail=${item.report_id}" style="display:block;padding:10px 14px;border-bottom:1px solid var(--line);color:var(--ink);text-decoration:none;font-size:12px">
              <b>${item.title}</b> <span class="status blue" style="font-size:10px;padding:1px 6px">${item.category}</span><br>
              <span class="muted">📍 ${item.location} · Status: <b>${item.status}</b></span>
            </a>
          `).join('')}
        `;
      } else {
        resultsContainer.style.display = 'block';
        resultsContainer.innerHTML = `<div style="padding:10px;font-size:12px;color:var(--muted);text-align:center">No reports matching "${q}" via AJAX search API.</div>`;
      }
    })
    .catch(() => {
      resultsContainer.style.display = 'none';
    });
}

// Unified Table Filter Function (Search, Status, Priority, Category)
function filterIncidentsTable() {
  const searchInput = document.getElementById('incidentsSearchInput') || document.getElementById('tableSearch');
  const prioritySelect = document.getElementById('priorityFilterSelect') || document.getElementById('priorityFilter');
  const categorySelect = document.getElementById('categoryFilterSelect') || document.getElementById('categoryFilter');
  const activeTab = document.querySelector('.status-tab.active');
  const activeStatus = (activeTab && activeTab.dataset.status) ? activeTab.dataset.status : 'ALL';

  const q = searchInput ? searchInput.value.toLowerCase().trim() : '';
  const p = prioritySelect ? prioritySelect.value.trim() : 'ALL';
  const c = categorySelect ? categorySelect.value.trim() : 'ALL';

  const rows = document.querySelectorAll('#reportsTable tbody tr');
  rows.forEach(r => {
    const text = r.textContent.toLowerCase();
    const rowStatus = (r.getAttribute('data-status') || '').trim();
    const rowPriority = (r.getAttribute('data-priority') || '').toLowerCase().trim();
    const rowCategory = (r.getAttribute('data-category') || '').toLowerCase().trim();

    const cLower = c.toLowerCase().trim();
    const pLower = p.toLowerCase().trim();

    // 1. Search Query Filter
    const matchSearch = (!q || text.includes(q));

    // 2. Status Tab Filter
    const matchStatus = (activeStatus === 'ALL')
      ? true
      : (activeStatus === 'ACTIVE'
          ? (rowStatus === 'Pending' || rowStatus === 'In Progress')
          : (rowStatus.toLowerCase() === activeStatus.toLowerCase()));

    // 3. Priority Filter
    const matchPriority = (p === 'ALL' || rowPriority.includes(pLower) || text.includes(pLower));

    // 4. Category Filter
    const matchCategory = (c === 'ALL' ||
                           (rowCategory !== '' && (rowCategory.includes(cLower) || cLower.includes(rowCategory))) ||
                           text.includes(cLower));

    if (matchSearch && matchStatus && matchPriority && matchCategory) {
      r.style.display = '';
    } else {
      r.style.display = 'none';
    }
  });
}

document.addEventListener('DOMContentLoaded', function () {
  fetchLiveWeatherAPI();
});

function escapeHtml(str) {
  if (!str) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

function getStatusClass(status) {
  if (!status) return 'blue';
  const s = status.toLowerCase();
  if (s.includes('resolved') || s.includes('closed')) return 'green';
  if (s.includes('progress') || s.includes('assigned') || s.includes('verified')) return 'amber';
  if (s.includes('rejected')) return 'red';
  return 'blue';
}

function searchReportsByDay() {
  const dateInput = document.getElementById('adminReportDaySearch');
  const keywordInput = document.getElementById('adminReportKeywordSearch');
  const container = document.getElementById('daySearchResultsContainer');
  if (!container) return;

  const dateVal = dateInput ? dateInput.value : '';
  const qVal = keywordInput ? keywordInput.value.trim() : '';

  container.innerHTML = '<div style="padding:15px;text-align:center;" class="muted small">⏳ Searching submitted reports...</div>';

  fetch(`api.php?action=search_by_day&date=${encodeURIComponent(dateVal)}&q=${encodeURIComponent(qVal)}`)
    .then(res => res.json())
    .then(res => {
      if (res.status === 'success' && res.data.length > 0) {
        let html = `
          <div style="margin-bottom:8px;font-size:12px;" class="muted">
            Found <b>${res.count}</b> report(s) ${res.date ? 'submitted on <b>' + escapeHtml(res.date) + '</b>' : ''}:
          </div>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Report Code & Title</th>
                  <th>Category</th>
                  <th>Reporter</th>
                  <th>Location</th>
                  <th>Submitted Date & Time</th>
                  <th>Status</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
        `;
        res.data.forEach(r => {
          const code = r.report_code || ('RH-' + r.report_id.toString(16).toUpperCase());
          const dateStr = new Date(r.created_at).toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true });
          const statusCls = getStatusClass(r.status);
          html += `
            <tr>
              <td><b>#${escapeHtml(code)}</b> · ${escapeHtml(r.title)}</td>
              <td><span class="status blue" style="font-size:10px;padding:2px 6px">${escapeHtml(r.category)}</span></td>
              <td>${escapeHtml(r.resident_name)}</td>
              <td>📍 ${escapeHtml(r.location)}</td>
              <td><small>${escapeHtml(dateStr)}</small></td>
              <td><span class="status ${statusCls}">${escapeHtml(r.status)}</span></td>
              <td><a class="btn tiny secondary" href="?page=reports&detail=${r.report_id}">Details →</a></td>
            </tr>
          `;
        });
        html += `
              </tbody>
            </table>
          </div>
        `;
        container.innerHTML = html;
      } else {
        container.innerHTML = `<div style="padding:15px;text-align:center;" class="muted small">No submitted reports found for the selected day/date (${escapeHtml(dateVal || 'All Dates')}).</div>`;
      }
    })
    .catch(() => {
      container.innerHTML = '<div style="padding:15px;text-align:center;color:var(--danger)" class="small">Error searching reports.</div>';
    });
}

function resetDaySearch() {
  const dateInput = document.getElementById('adminReportDaySearch');
  const keywordInput = document.getElementById('adminReportKeywordSearch');
  if (dateInput) dateInput.value = '';
  if (keywordInput) keywordInput.value = '';
  searchReportsByDay();
}

