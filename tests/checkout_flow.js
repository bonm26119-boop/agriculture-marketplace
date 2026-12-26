const fs = require("fs");
const vm = require("vm");

const [baseUrl, productIdText, scriptPath] = process.argv.slice(2);
const productId = Number(productIdText);
let sessionCookie = "";
const request = async path => {
    const response = await fetch(`${baseUrl}/${path}`, {
        headers: { Cookie: sessionCookie },
        redirect: "manual"
    });
    if (!response.ok) {
        const location = response.headers.get("location");
        throw new Error(`${path} returned HTTP ${response.status}${location ? ` (${location})` : ""}`);
    }
    return response.text();
};

function makeElement(properties) {
    const listeners = {};
    const classes = new Set();
    return Object.assign({
        dataset: {},
        hidden: false,
        value: "",
        textContent: "",
        options: [],
        children: {},
        classList: {
            add: value => classes.add(value),
            remove: value => classes.delete(value),
            contains: value => classes.has(value),
            toggle: value => {
                if (classes.has(value)) {
                    classes.delete(value);
                    return false;
                }
                classes.add(value);
                return true;
            }
        },
        addEventListener: (name, callback) => {
            listeners[name] = callback;
        },
        listener: name => listeners[name],
        setAttribute: () => {},
        focus: () => {},
        querySelector: selector => properties.children && properties.children[selector],
        querySelectorAll: () => [],
        replaceChildren: () => {},
        appendChild: () => {},
        append: () => {},
        closest: () => null
    }, properties);
}

function createDocument(card, categoryOptions) {
    const ids = [
        "searchInput", "categoryFilter", "productContainer", "emptyState", "cartBtn",
        "cartCount", "cartOverlay", "cartClose", "cartItems", "cartTotal", "clearCart",
        "themeToggle", "themeIcon", "themeLabel", "languageSelect", "menuToggle",
        "navLinks", "toast"
    ];
    const elements = Object.fromEntries(ids.map(id => [id, makeElement({})]));
    elements.categoryFilter.options = categoryOptions;
    elements.languageSelect.value = "en";
    elements.productContainer.addEventListener = (name, callback) => {
        elements.productContainer[`on${name}`] = callback;
    };

    return {
        elements,
        document: {
            body: makeElement({}),
            documentElement: { lang: "en" },
            createElement: () => makeElement({}),
            getElementById: id => elements[id],
            querySelectorAll: selector => {
                if (selector === ".product-card") return [card];
                return [];
            },
            addEventListener: () => {}
        }
    };
}

async function main() {
    const bootstrapResponse = await fetch(`${baseUrl}/test_session_bootstrap.php`, {
        redirect: "manual"
    });
    const setCookie = bootstrapResponse.headers.get("set-cookie");
    if (!bootstrapResponse.ok || !setCookie) {
        throw new Error("The isolated customer session could not be initialized.");
    }
    sessionCookie = setCookie.split(";")[0];

    const sessionStateText = await request("test_session_probe.php");
    let sessionState;
    try {
        sessionState = JSON.parse(sessionStateText);
    } catch (error) {
        throw new Error(`The isolated session probe returned invalid JSON: ${sessionStateText.slice(0, 500)}`);
    }
    if (!sessionState.user || sessionState.user.full_name !== "CLI Buyer") {
        throw new Error(`The isolated customer session was not retained: ${JSON.stringify(sessionState)}`);
    }

    const storefront = await request("index.php");
    const cards = storefront.match(/<article class="product-card"[\s\S]*?<\/article>/g) || [];
    const markup = cards.find(card => {
        const match = card.match(/data-product-id="(\d+)"/);
        return match && Number(match[1]) === productId;
    });
    if (!markup) throw new Error("The requested database product was not rendered.");

    const dataset = {};
    const attributes = {
        "product-id": "productId",
        category: "category",
        price: "price",
        "price-signature": "priceSignature",
        unit: "unit",
        stock: "stock"
    };
    for (const [attribute, property] of Object.entries(attributes)) {
        const match = markup.match(new RegExp(`data-${attribute}="([^"]*)"`));
        if (!match) throw new Error(`Rendered product is missing data-${attribute}.`);
        dataset[property] = match[1];
    }
    if (!/^[a-f0-9]{64}$/.test(dataset.priceSignature)) {
        throw new Error("Rendered product price signature is missing or malformed.");
    }

    const heading = makeElement({ textContent: "Integration flow item" });
    const categoryLabel = makeElement({});
    const priceLabel = makeElement({});
    const addButton = makeElement({});
    const card = makeElement({
        dataset,
        querySelector: selector => ({
            h3: heading,
            "[data-category-label]": categoryLabel,
            "[data-price-label]": priceLabel,
            ".add-to-cart": addButton
        }[selector])
    });
    addButton.closest = selector => selector === ".product-card" ? card : null;

    const categoryOptions = ["all", "vegetables", "fruits", "grains", "pulses", "oilseeds", "coffee", "spices"]
        .map(value => ({ value, textContent: "" }));
    const { document, elements } = createDocument(card, categoryOptions);
    const storage = new Map();
    const localStorage = {
        getItem: key => storage.has(key) ? storage.get(key) : null,
        setItem: (key, value) => storage.set(key, String(value))
    };
    const storefrontContext = {
        document,
        localStorage,
        setTimeout: () => 1,
        clearTimeout: () => {},
        console
    };
    vm.runInNewContext(fs.readFileSync(scriptPath, "utf8"), storefrontContext, {
        filename: "script.js"
    });

    const addClick = {
        target: {
            closest: selector => selector === ".add-to-cart" ? addButton : null
        }
    };
    elements.productContainer.onclick(addClick);
    elements.productContainer.onclick(addClick);
    const storedCart = JSON.parse(localStorage.getItem("agriCart"));
    if (storedCart.length !== 1 || Number(storedCart[0].quantity) !== Number(dataset.stock)) {
        throw new Error("script.js did not persist the decimal-stock cart quantity as expected.");
    }

    const checkoutHtml = await request("checkout.php");
    const inlineScript = [...checkoutHtml.matchAll(/<script>([\s\S]*?)<\/script>/g)].pop();
    if (!inlineScript) throw new Error("Checkout page did not render its submit handler.");

    const checkoutElements = {
        addressId: makeElement({ value: "new" }),
        newAddressFields: makeElement({ querySelectorAll: () => [] }),
        checkoutForm: makeElement({}),
        checkoutItems: makeElement({ value: "[]" }),
        checkoutPrices: makeElement({ value: "{}" })
    };
    checkoutElements.checkoutForm.addEventListener = (name, callback) => {
        checkoutElements.checkoutForm[`on${name}`] = callback;
    };
    const checkoutContext = {
        document: {
            getElementById: id => checkoutElements[id]
        },
        localStorage,
        alert: message => {
            throw new Error(`Checkout submit handler alerted: ${message}`);
        },
        console
    };
    vm.runInNewContext(inlineScript[1], checkoutContext, {
        filename: "checkout-submit-handler.js"
    });
    const submitEvent = { prevented: false, preventDefault() { this.prevented = true; } };
    checkoutElements.checkoutForm.onsubmit(submitEvent);
    if (submitEvent.prevented) throw new Error("Checkout submit handler rejected the cart.");

    const csrf = checkoutHtml.match(/name="csrf_token" value="([^"]+)"/);
    const checkoutToken = checkoutHtml.match(/name="checkout_token" value="([^"]+)"/);
    if (!csrf || !checkoutToken) throw new Error("Checkout form omitted its security tokens.");

    process.stdout.write(JSON.stringify({
        itemsJson: checkoutElements.checkoutItems.value,
        pricesJson: checkoutElements.checkoutPrices.value,
        csrfToken: csrf[1],
        checkoutToken: checkoutToken[1],
        sessionCookie,
        stock: dataset.stock,
        signature: dataset.priceSignature
    }));
}

main().catch(error => {
    console.error(error.stack || error.message);
    process.exitCode = 1;
});
