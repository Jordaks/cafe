// Common JavaScript for The Malvar Bat Cave Cafe

// Toggle Profile Dropdown
function toggleProfile() {
	const menu = document.getElementById("profileMenu");
	const cartMenu = document.getElementById("cartMenu");

	if (menu) {
		menu.classList.toggle("active");
	}

	if (cartMenu) {
		cartMenu.classList.remove("active");
	}
}

// Toggle Cart Dropdown
function toggleCart() {
	const menu = document.getElementById("cartMenu");
	const profileMenu = document.getElementById("profileMenu");

	if (menu) {
		menu.classList.toggle("active");
	}

	if (profileMenu) {
		profileMenu.classList.remove("active");
	}
}

// Close dropdowns when clicking outside
document.addEventListener("click", function (event) {
	const profileDropdown = document.querySelector(".profile-dropdown");
	const cartDropdown = document.querySelector(".cart-dropdown");
	const profileMenu = document.getElementById("profileMenu");
	const cartMenu = document.getElementById("cartMenu");

	if (
		profileDropdown &&
		profileMenu &&
		!profileDropdown.contains(event.target)
	) {
		profileMenu.classList.remove("active");
	}

	if (cartDropdown && cartMenu && !cartDropdown.contains(event.target)) {
		cartMenu.classList.remove("active");
	}
});

// Logout function
function logout() {
	if (confirm("Are you sure you want to logout?")) {
		window.location.href = "login.php?logout=1";
	}
}

// Update cart quantity
function updateQuantity(index, change) {
	fetch("update-cart.php", {
		method: "POST",
		headers: {
			"Content-Type": "application/x-www-form-urlencoded",
		},
		body: `index=${index}&change=${change}`,
	})
		.then((response) => response.json())
		.then(() => {
			location.reload();
		})
		.catch((error) => {
			console.error("Error:", error);
			location.reload();
		});
}

// Checkout
function checkout() {
	alert("Checkout functionality will be implemented soon!");
	// window.location.href = 'checkout.php';
}

// Copy GCash number
function copyGcashNumber() {
	const number = "09636996688";
	if (navigator.clipboard) {
		navigator.clipboard
			.writeText(number)
			.then(() => {
				alert("GCash number copied to clipboard!");
			})
			.catch(() => {
				// Fallback for older browsers
				const textArea = document.createElement("textarea");
				textArea.value = number;
				document.body.appendChild(textArea);
				textArea.select();
				document.execCommand("copy");
				document.body.removeChild(textArea);
				alert("GCash number copied to clipboard!");
			});
	}
}

// Preview image for file upload
function previewImage(input) {
	const preview = document.getElementById("preview");
	const previewDiv = document.getElementById("imagePreview");

	if (input.files && input.files[0]) {
		const reader = new FileReader();
		reader.onload = function (e) {
			if (preview) {
				preview.src = e.target.result;
			}
			if (previewDiv) {
				previewDiv.style.display = "block";
			}
		};
		reader.readAsDataURL(input.files[0]);
	}
}

// Close modal
function closeModal() {
	const modal = document.getElementById("successModal");
	if (modal) {
		modal.style.display = "none";
	}
}

// Search menu items - Updated to scroll and highlight
function searchMenu(event) {
	// Prevent default behavior
	if (event) {
		event.preventDefault();
	}

	const input = document.getElementById("searchInput");
	if (!input) {
		console.error("Search input not found");
		return;
	}

	const searchTerm = input.value.toLowerCase().trim();

	if (!searchTerm) {
		alert("Please enter a search term");
		return;
	}

	// Get all searchable items from menu cards and product cards
	const items = [
		...document.querySelectorAll(".menu-card"),
		...document.querySelectorAll(".product-card"),
		...document.querySelectorAll("a[data-category]"),
	];

	let firstMatch = null;

	// Search through all items
	for (const item of items) {
		const name = item.querySelector("h3")?.textContent.toLowerCase() || "";
		const desc = item.querySelector("p")?.textContent.toLowerCase() || "";

		if (name.includes(searchTerm) || desc.includes(searchTerm)) {
			firstMatch = item;
			break;
		}
	}

	if (!firstMatch) {
		// If not found on current page, redirect to menu page
		const currentPage = window.location.pathname.split("/").pop();
		if (currentPage === "coffee-landing.php" || currentPage === "") {
			window.location.href = `special-menu.php?search=${encodeURIComponent(
				input.value
			)}`;
		} else {
			alert(`No results found for "${input.value}"`);
		}
		return;
	}

	// Calculate scroll position to center the item
	const headerOffset = 100; // Account for fixed header
	const elementPosition = firstMatch.getBoundingClientRect().top;
	const offsetPosition = elementPosition + window.pageYOffset - headerOffset;

	// Scroll to the item
	window.scrollTo({
		top: offsetPosition,
		behavior: "smooth",
	});

	// Add highlight effect
	firstMatch.classList.add("search-highlight");
	setTimeout(() => firstMatch.classList.remove("search-highlight"), 2000);
}

// Dark Mode Toggle - Simple version
function toggleDarkMode() {
	document.body.classList.toggle("dark-mode");

	// Save preference
	if (document.body.classList.contains("dark-mode")) {
		localStorage.setItem("darkMode", "enabled");
	} else {
		localStorage.setItem("darkMode", "disabled");
	}

	// Update icon
	updateDarkModeIcon();
}

// Update dark mode icon
function updateDarkModeIcon() {
	const icon = document.getElementById("darkModeIcon");
	if (!icon) return;

	if (document.body.classList.contains("dark-mode")) {
		icon.src = "images/lightmode.png";
		icon.alt = "Light Mode";
	} else {
		icon.src = "images/darkmode.png";
		icon.alt = "Dark Mode";
	}
}

// Initialize on load
(function () {
	// Apply saved preference immediately
	if (localStorage.getItem("darkMode") === "enabled") {
		document.body.classList.add("dark-mode");
	}

	// Update icon when page loads
	window.addEventListener("load", updateDarkModeIcon);
})();

// Debug: Log when script is loaded
console.log("✅ Cafe common script loaded");
