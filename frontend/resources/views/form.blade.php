@extends('layouts.app')
@section('content')
<!-- Background Wrapper Extended to include footer -->
<div class="min-h-screen pt-24 pb-0 relative overflow-hidden">
  <!-- Enhanced Animated Background Component -->
  @include('components.animated-background', ['showWatermark' => false])

  <div class="container mx-auto px-6 relative z-10">
    <!-- Header -->
    <div class="max-w-6xl mx-auto mb-8">
      <!-- Breadcrumb -->
      <div class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300 mb-4">
        <a href="/" class="hover:text-[#B62A2D] transition-colors">
          <i data-lucide="home" style="width:18px;height:18px"></i>
        </a>
        <span>/</span>
        <span class="font-medium">{{ __('form.title') }}</span>
      </div>
      <h1 class="text-4xl md:text-5xl font-bold text-[#222223] dark:text-[#FEFEFE] mb-4">{{ __('form.title') }}</h1>
      <p class="text-lg text-gray-700 dark:text-gray-300">{{ __('form.subtitle') }}</p>
    </div>

    <!-- Form Card -->
    <div class="max-w-6xl mx-auto">
      <div class="glass-card-strong rounded-2xl p-8 md:p-12 animate-fade-in">

        {{-- Laravel Validation Errors Display --}}
        @if ($errors->any())
        <div class="mb-6 p-4 bg-red-100 dark:bg-red-900/30 border border-red-400 dark:border-red-600 rounded-xl">
          <div class="flex items-start gap-3">
            <svg class="w-6 h-6 text-red-500 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
            </svg>
            <div>
              <h4 class="font-semibold text-red-700 dark:text-red-400 mb-2">Validation Error (Server)</h4>
              <ul class="text-sm text-red-600 dark:text-red-300 space-y-1">
                @foreach ($errors->all() as $error)
                  <li>• {{ $error }}</li>
                @endforeach
              </ul>
            </div>
          </div>
        </div>
        @endif

        <form id="certForm" method="POST" action="{{ route('certificate.store') }}" enctype="multipart/form-data">
        @csrf
        
        <p class="mb-8 text-gray-700 dark:text-gray-300">
          {{ __('form.internalElsewhere') }}
          <a href="{{ route('internal.create') }}" class="font-semibold text-[#B62A2D] dark:text-[#f08a8c] underline">{{ __('internal.title') }}</a>
        </p>

        <!-- File Upload -->
        <div id="fileUploadSection" class="mb-8">
          <label class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">{{ __('form.fileUpload') }} <span class="text-red-500">*</span></label>
          <div id="fileDropZone" class="relative glass-input border-2 border-dashed border-[#B62A2D]/30 rounded-2xl p-6 text-center hover:border-[#B62A2D] transition-all duration-300 hover:bg-white/80 dark:hover:bg-[#333334]/80">
            <!-- Drag-over overlay -->
            <div id="dropOverlay" class="pointer-events-none hidden absolute inset-0 flex flex-col items-center justify-center gap-2 rounded-2xl bg-[#222223]/80 backdrop-blur-md border border-dashed border-[#B62A2D]">
              <i data-lucide="paperclip" class="text-[#B62A2D]" style="width:32px;height:32px"></i>
              <span class="text-sm md:text-base text-[#FEFEFE] font-medium tracking-wide">{{ __('form.dropHere') }}</span>
            </div>
            <input type="file" id="fileInput" name="berkas" accept=".jpg,.jpeg,.png,.pdf" class="hidden" />
            <div id="fileDropper" class="cursor-pointer">
              <i data-lucide="upload" class="mx-auto mb-3 text-gray-400" style="width:40px;height:40px"></i>
              <p class="text-gray-600 dark:text-gray-400 text-sm mb-2">{{ __('form.fileUploadDesc') }}</p>
              <button type="button" onclick="document.getElementById('fileInput').click()" class="mt-2 px-5 py-2 bg-[#B62A2D] text-white text-sm rounded-lg hover:bg-[#9a2426] transition-colors">{{ __('form.chooseFile') }}</button>
            </div>
            <div id="filePreviewContainer" class="mt-4"></div>
            <button type="button" id="removeFileButton" class="hidden mt-4 px-4 py-2 bg-[#B62A2D] text-white rounded-lg hover:bg-[#9a2426] transition-colors mx-auto">{{ __('form.removeFile') }}</button>
          </div>
          <p id="autofillStatus" role="status" class="mt-3 font-semibold text-gray-700 dark:text-gray-200 empty:hidden"
            data-url="{{ route('certificate.suggest') }}" data-reading="{{ __('form.autofillReading') }}" data-done="{{ __('form.autofillDone') }}" data-none="{{ __('form.autofillNone') }}"></p>
        </div>

        <!-- TOP SECTION: Event Names (Full Width) -->
        <div class="mb-6">
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
            <!-- Event Name (ID) -->
            <div id="eventNameFieldsWrapper">
              <label class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">{{ __('form.eventName') }} <span class="text-red-500">*</span></label>
              
              <div id="eventNameTextWrapper">
                <input type="text" name="nama_kegiatan" id="eventNameText" required placeholder="{{ __('form.eventNamePlaceholder') }}" class="w-full px-4 py-3 rounded-lg glass-input focus:ring-2 focus:ring-[#B62A2D] focus:border-transparent transition-all" />
              </div>
            </div>

            <!-- Event Name (EN) -->
            <div id="eventNameEngWrapper">
              <label class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">{{ __('form.eventNameEng') }}</label>
              <input type="text" name="nama_kegiatan_inggris" id="eventNameEng" placeholder="{{ __('form.eventNameEngPlaceholder') }}" class="w-full px-4 py-3 rounded-lg glass-input focus:ring-2 focus:ring-[#B62A2D] focus:border-transparent transition-all" />
            </div>
          </div>
        </div>

        <!-- Two Column Layout: Left (Auto-fill) and Right (User Input) -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
          <!-- LEFT COLUMN: Auto-filled fields from event data -->
          <div id="leftColumn" class="space-y-5">
            <!-- Organizer -->
            <div>
              <label class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">
                {{ __('form.organizer') }} <span class="text-red-500">*</span>
              </label>
              <input type="text" name="penyelenggara" id="organizerInput" placeholder="{{ __('form.organizerPlaceholder') }}" class="w-full px-4 py-3 rounded-lg glass-input focus:ring-2 focus:ring-[#B62A2D] focus:border-transparent transition-all bg-gray-50 dark:bg-gray-800/50" required />
            </div>

            <!-- Academic Year -->
            <div>
              <label class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">{{ __('form.academicYear') }}</label>
              <input type="text" name="tahun_akademik" id="academicYearInput" placeholder="{{ __('form.academicYearPlaceholder') }}" class="w-full px-4 py-3 rounded-lg glass-input focus:ring-2 focus:ring-[#B62A2D] focus:border-transparent transition-all bg-gray-50 dark:bg-gray-800/50" />
            </div>

            <!-- Start Date + End Date (2 columns) -->
            <div id="dateFieldsWrapper" class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <label class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2" for="startDate"><span id="startDateLabel">{{ __('form.startDate') }}</span> <span class="text-red-500" id="startDateRequired">*</span></label>
                <input type="date" name="tanggal_mulai" id="startDate" class="w-full px-4 py-3 rounded-lg glass-input focus:ring-2 focus:ring-[#B62A2D] focus:border-transparent transition-all bg-gray-50 dark:bg-gray-800/50" required />
              </div>
              <div id="endDateField">
                <label class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2" for="endDate">{{ __('form.endDate') }} <span class="text-red-500" id="endDateRequired">*</span></label>
                <input type="date" name="tanggal_selesai" id="endDate" data-after="startDate" class="w-full px-4 py-3 rounded-lg glass-input focus:ring-2 focus:ring-[#B62A2D] focus:border-transparent transition-all bg-gray-50 dark:bg-gray-800/50" required />
              </div>
            </div>
            <div class="flex items-center gap-3">
              <input type="checkbox" id="singleDate" class="h-5 w-5 text-[#B62A2D] border-gray-300 rounded focus:ring-[#B62A2D]" />
              <label for="singleDate" class="text-sm text-gray-700 dark:text-gray-300">{{ __('form.singleDate') }}</label>
            </div>
          </div>

          <!-- RIGHT COLUMN: User input fields -->
          <div id="rightColumn" class="space-y-5">
            <!-- Name -->
            <div id="nameFieldWrapper">
              <label class="block text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">
                {{ __('form.name') }} <span class="text-red-500">*</span>
              </label>
              <input type="text" name="nama" id="nameInput" placeholder="{{ __('form.namePlaceholder') }}" class="w-full px-4 py-3 rounded-lg glass-input focus:ring-2 focus:ring-[#B62A2D] focus:border-transparent transition-all" required />
            </div>

            <!-- Confirmation Checkbox -->
            <div class="flex items-center gap-3 pt-2">
              <input type="checkbox" id="confirmData" name="confirmData" class="h-5 w-5 text-[#B62A2D] border-gray-300 rounded focus:ring-[#B62A2D]" required />
              <label for="confirmData" class="text-sm text-gray-700 dark:text-gray-300">{{ __('form.confirmData') }}</label>
            </div>

            <!-- Action Buttons (Smaller, Horizontal) -->
            <div class="flex flex-row gap-3 pt-2">
              <button id="submitBtn" type="button" class="flex-1 px-4 py-3 bg-[#222223] dark:bg-[#B62A2D] text-white rounded-lg font-semibold text-sm flex items-center justify-center gap-2 hover:bg-[#333334] dark:hover:bg-[#d5575e] transform transition-all duration-300 shadow-lg glow-red relative overflow-hidden group">
                <span class="absolute inset-0 bg-gradient-to-r from-transparent via-white/10 to-transparent -translate-x-full group-hover:translate-x-full transition-transform duration-700"></span>
                <i data-lucide="send" style="width:16px;height:16px"></i>
                {{ __('form.submitBtn') }}
              </button>
              <a href="/form" class="flex-1 px-4 py-3 glass-card hover:bg-white/80 dark:hover:bg-[#3D3D3E]/80 border-2 border-[#B62A2D]/30 hover:border-[#B62A2D] text-[#B62A2D] rounded-lg font-semibold text-sm flex items-center justify-center gap-2 transition-all duration-300">
                <i data-lucide="rotate-ccw" style="width:16px;height:16px"></i>
                {{ __('form.resetBtn') }}
              </a>
            </div>
          </div>
        </div>
        </form>
      </div>

      <!-- Processing Modal with Sheriff Icon -->
      <div id="processingModal" class="fixed inset-0 z-50 hidden items-center justify-center glass-overlay">
        <div class="glass-card-strong rounded-2xl px-8 py-6 max-w-sm w-full flex flex-col items-center text-center gap-4 animate-fade-in">
          <img src="/assets/sheriff.png" alt="Loading" class="w-16 h-16 animate-spin" style="animation: sheriff-spin 1.5s linear infinite; filter: drop-shadow(0 4px 12px rgba(182, 42, 45, 0.3));" />
          <div>
            <p class="text-lg font-semibold text-[#222223] dark:text-[#FEFEFE]">{{ __('form.processingTitle') }}</p>
            <p class="text-sm text-gray-600 dark:text-gray-300 mt-1">{{ __('form.processingDesc') }}</p>
          </div>
        </div>
      </div>
    </div>

    <!-- Footer Section - Inside z-10 container for proper layering -->
    @include('partials.footer')
  </div>
</div>

{{-- Hide the default footer from layout since it's included above --}}
@section('hide_footer', true)

<!-- Toast Notification Container -->
<div id="toastContainer" class="fixed top-24 right-6 z-50 flex flex-col gap-3 pointer-events-none"></div>

<!-- Custom Validation Script -->
<script>
document.addEventListener('DOMContentLoaded', function() {
  const form = document.getElementById('certForm');
  const fileInput = document.getElementById('fileInput');
  // Field label mapping for display names
  const fieldLabels = {
    'nama': '{{ __("form.name") }}',
    'penyelenggara': '{{ __("form.organizer") }}',
    'tanggal_kegiatan': '{{ __("form.eventDate") }}',
    'tanggal_mulai': '{{ __("form.startDate") }}',
    'tanggal_selesai': '{{ __("form.endDate") }}',
    'nama_kegiatan': '{{ __("form.eventName") }}',
    'confirmData': '{{ __("form.confirmData") }}',
    'fileInput': '{{ __("form.fileUpload") }}'
  };

  // Remove default browser validation
  form.setAttribute('novalidate', 'true');

  // Create toast notification
  function showToast(errors) {
    const container = document.getElementById('toastContainer');
    
    // Remove existing toasts
    container.innerHTML = '';
    
    const toast = document.createElement('div');
    toast.className = 'pointer-events-auto glass-card-strong rounded-xl p-4 shadow-2xl border border-red-400/30 animate-slide-in-right max-w-sm';
    toast.innerHTML = `
      <div class="flex items-start gap-3">
        <div class="flex-shrink-0 w-8 h-8 bg-red-500/20 rounded-full flex items-center justify-center">
          <svg class="w-5 h-5 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
          </svg>
        </div>
        <div class="flex-1">
          <h4 class="font-semibold text-[#222223] dark:text-[#FEFEFE] text-sm mb-2">{{ __('form.validationError') ?? 'Lengkapi Data Berikut' }}</h4>
          <ul class="text-xs text-gray-600 dark:text-gray-400 space-y-1">
            ${errors.map(err => `<li class="flex items-center gap-2"><span class="w-1.5 h-1.5 bg-red-500 rounded-full"></span>${err}</li>`).join('')}
          </ul>
        </div>
        <button onclick="this.closest('#toastContainer > div').remove()" class="flex-shrink-0 text-gray-400 hover:text-gray-600 transition-colors">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
          </svg>
        </button>
      </div>
    `;
    
    container.appendChild(toast);
    
    // Auto dismiss after 5 seconds
    setTimeout(() => {
      if (toast.parentNode) {
        toast.classList.add('animate-slide-out-right');
        setTimeout(() => toast.remove(), 300);
      }
    }, 5000);
  }

  // Add error state to field
  function addErrorState(field) {
    field.classList.add('border-red-500', 'ring-2', 'ring-red-500/30', 'animate-shake');
    
    // Remove shake after animation
    setTimeout(() => {
      field.classList.remove('animate-shake');
    }, 500);
  }

  // Remove error state from field
  function removeErrorState(field) {
    field.classList.remove('border-red-500', 'ring-2', 'ring-red-500/30', 'animate-shake');
  }

  // Add input listeners to remove error state on input
  const inputs = form.querySelectorAll('input[required]');
  inputs.forEach(input => {
    input.addEventListener('input', () => removeErrorState(input));
    input.addEventListener('change', () => removeErrorState(input));
  });

  // File input listener
  fileInput.addEventListener('change', () => {
    const dropZone = document.getElementById('fileDropZone');
    removeErrorState(dropZone);
  });

  // Checkbox listener
  const checkbox = document.getElementById('confirmData');
  checkbox.addEventListener('change', () => removeErrorState(checkbox));

  // One-day events have a single date, sent as tanggal_kegiatan
  const singleDate = document.getElementById('singleDate');
  const startDate = document.getElementById('startDate');
  const endDate = document.getElementById('endDate');
  function applySingleDate() {
    const single = singleDate.checked;
    startDate.name = single ? 'tanggal_kegiatan' : 'tanggal_mulai';
    document.getElementById('startDateLabel').textContent = fieldLabels[startDate.name];
    document.getElementById('endDateField').classList.toggle('hidden', single);
    endDate.disabled = single;
    endDate.required = !single;
    removeErrorState(endDate);
  }
  singleDate.addEventListener('change', applySingleDate);
  applySingleDate(); // The browser may restore the checkbox after going back

  // Submit button click handler (NOT form submit - full control, no race conditions)
  const submitBtn = document.getElementById('submitBtn');
  submitBtn.addEventListener('click', function() {
    const errors = [];
    let firstErrorField = null;
    
    // Re-query inputs fresh each time to get current required state
    const currentInputs = form.querySelectorAll('input:not([type="checkbox"]):not([type="radio"]):not([type="file"]):not([type="hidden"])');
    
    // Check required text/date inputs
    currentInputs.forEach(input => {
      if (input.hasAttribute('required') && !input.value.trim()) {
        const label = fieldLabels[input.name] || input.name;
        if (!errors.includes(label)) {
          errors.push(label);
        }
        addErrorState(input);
        if (!firstErrorField) firstErrorField = input;
      }
    });

    // Check file input
    if (!fileInput.files || fileInput.files.length === 0) {
      const dropZone = document.getElementById('fileDropZone');
      errors.push(fieldLabels['fileInput']);
      addErrorState(dropZone);
      if (!firstErrorField) firstErrorField = dropZone;
    }

    // Check checkbox
    if (!checkbox.checked) {
      errors.push(fieldLabels['confirmData']);
      addErrorState(checkbox);
      if (!firstErrorField) firstErrorField = checkbox;
    }

    // If errors exist, show toast and DO NOT proceed
    if (errors.length > 0) {
      showToast(errors);
      
      // Scroll to first error field
      if (firstErrorField) {
        firstErrorField.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (firstErrorField.focus) firstErrorField.focus();
      }
      
      // Stop here - do NOT show loading or submit
      return;
    }
    
    // === ALL VALIDATION PASSED ===
    // Show processing modal FIRST
    const processingModal = document.getElementById('processingModal');
    if (processingModal) {
      processingModal.classList.remove('hidden');
      processingModal.classList.add('flex');
    }
    
    // Disable button to prevent double-click
    submitBtn.disabled = true;
    submitBtn.style.opacity = '0.7';
    submitBtn.style.cursor = 'not-allowed';
    
    // Submit the form programmatically
    form.submit();
  });
});
</script>

<style>
/* Shake Animation */
@keyframes shake {
  0%, 100% { transform: translateX(0); }
  10%, 30%, 50%, 70%, 90% { transform: translateX(-4px); }
  20%, 40%, 60%, 80% { transform: translateX(4px); }
}

.animate-shake {
  animation: shake 0.5s ease-in-out;
}

/* Slide In Right Animation */
@keyframes slide-in-right {
  from {
    transform: translateX(100%);
    opacity: 0;
  }
  to {
    transform: translateX(0);
    opacity: 1;
  }
}

.animate-slide-in-right {
  animation: slide-in-right 0.3s ease-out forwards;
}

/* Slide Out Right Animation */
@keyframes slide-out-right {
  from {
    transform: translateX(0);
    opacity: 1;
  }
  to {
    transform: translateX(100%);
    opacity: 0;
  }
}

.animate-slide-out-right {
  animation: slide-out-right 0.3s ease-in forwards;
}

/* Error state for file drop zone */
#fileDropZone.border-red-500 {
  border-color: rgb(239 68 68) !important;
}

/* Sheriff Spin Animation for Processing Modal */
@keyframes sheriff-spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}

/* Dark mode sheriff icon */
.dark #processingModal img {
  filter: invert(1) drop-shadow(0 4px 12px rgba(182, 42, 45, 0.5)) !important;
}
</style>
@endsection
