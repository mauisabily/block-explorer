/**
 * Three.js Blockchain 3D Visualizer
 * Creates an interactive rotating neon 3D blockchain in the dashboard hero section.
 */

class BlockchainVisualizer {
    constructor(containerId) {
        this.container = document.getElementById(containerId);
        if (!this.container) return;

        this.blocks = [];
        this.cubes = [];
        this.lines = [];
        this.raycaster = new THREE.Raycaster();
        this.mouse = new THREE.Vector2();
        this.hoveredCube = null;

        this.init();
    }

    async init() {
        this.setupScene();
        await this.loadData();
        this.createBlockchain();
        this.createConstellation();
        this.setupEventListeners();
        this.animate();
    }

    setupScene() {
        // Scene & Camera
        this.scene = new THREE.Scene();
        this.scene.fog = new THREE.FogExp2(0x070b19, 0.05);

        const width = this.container.clientWidth;
        const height = this.container.clientHeight;
        this.camera = new THREE.PerspectiveCamera(45, width / height, 0.1, 100);
        this.camera.position.set(0, 0, 15);

        // Renderer
        this.renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
        this.renderer.setSize(width, height);
        this.renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
        this.container.appendChild(this.renderer.domElement);

        // Ambient Light
        const ambientLight = new THREE.AmbientLight(0xffffff, 0.4);
        this.scene.add(ambientLight);

        // Neon Glow Directional Lights
        const light1 = new THREE.DirectionalLight(0x00f2fe, 0.8);
        light1.position.set(5, 5, 5);
        this.scene.add(light1);

        const light2 = new THREE.DirectionalLight(0x9d4edd, 0.8);
        light2.position.set(-5, -5, 5);
        this.scene.add(light2);
    }

    async loadData() {
        try {
            const res = await fetch('/api/blocks?limit=8');
            if (res.ok) {
                const data = await res.json();
                if (Array.isArray(data) && data.length > 0) {
                    // Reverse to show oldest left to newest right
                    this.blocks = data.reverse();
                    return;
                }
            }
        } catch (e) {
            console.warn('Using fallback mock data for 3D viz.');
        }

        // Fallback dummy blocks if DB is empty or offline
        this.blocks = Array.from({ length: 8 }, (_, i) => ({
            height: 100 + i,
            hash: '0000000000000000000000000000000000000000000' + i,
            tx_count: i + 1
        }));
    }

    createBlockchain() {
        const spacing = 2.8;
        const totalWidth = (this.blocks.length - 1) * spacing;
        const startX = -totalWidth / 2;

        this.blocks.forEach((block, idx) => {
            const x = startX + idx * spacing;
            const y = Math.sin(idx * 0.8) * 0.5; // Wave effect
            const z = 0;

            // Group to hold block mesh parts
            const blockGroup = new THREE.Group();
            blockGroup.position.set(x, y, z);
            blockGroup.userData = { blockHeight: block.height };

            // 1. Transparent inner glowing cube
            const innerGeom = new THREE.BoxGeometry(1.2, 1.2, 1.2);
            const innerMat = new THREE.MeshPhongMaterial({
                color: 0x00f2fe,
                emissive: 0x0d3c52,
                transparent: true,
                opacity: 0.35,
                shininess: 80
            });
            const innerCube = new THREE.Mesh(innerGeom, innerMat);
            blockGroup.add(innerCube);

            // 2. Wireframe outer cube (Cyberpunk Grid)
            const outerGeom = new THREE.BoxGeometry(1.22, 1.22, 1.22);
            const edgeGeom = new THREE.EdgesGeometry(outerGeom);
            const edgeMat = new THREE.LineBasicMaterial({
                color: 0x00f2fe,
                linewidth: 2
            });
            const outerWireframe = new THREE.LineSegments(edgeGeom, edgeMat);
            blockGroup.add(outerWireframe);

            // Store references for raycasting and animation
            blockGroup.userData.innerCube = innerCube;
            blockGroup.userData.outerWireframe = outerWireframe;
            blockGroup.userData.originalColor = 0x00f2fe;
            blockGroup.userData.txCount = parseInt(block.tx_count || 1);

            // Orbiting/Branching transaction particles
            const txCount = Math.min(blockGroup.userData.txCount, 8); // cap visual satellites to 8
            const particles = [];

            // Create a sub-group for the branches so we can rotate them independently
            const branchGroup = new THREE.Group();
            blockGroup.add(branchGroup);
            blockGroup.userData.branchGroup = branchGroup;

            for (let i = 0; i < txCount; i++) {
                // Sphere for the transaction
                const particleGeom = new THREE.SphereGeometry(0.1, 8, 8);
                const particleMat = new THREE.MeshPhongMaterial({
                    color: 0xff00aa, // Neon pink
                    emissive: 0x440022,
                    shininess: 100
                });
                const sphere = new THREE.Mesh(particleGeom, particleMat);

                // Position in a branching starburst pattern around the block
                const angle = i * (Math.PI * 2 / txCount);
                const radius = 1.5; // Distance from block center
                // Distribute branches in a 3D spherical pattern by adding a Y offset
                const localX = Math.cos(angle) * radius;
                const localZ = Math.sin(angle) * radius;
                const localY = (i % 2 === 0 ? 0.35 : -0.35); // Alternate up/down for branching effect

                sphere.position.set(localX, localY, localZ);
                branchGroup.add(sphere);

                // Line connecting block center (0,0,0) to transaction sphere
                const points = [
                    new THREE.Vector3(0, 0, 0),
                    new THREE.Vector3(localX, localY, localZ)
                ];
                const lineGeom = new THREE.BufferGeometry().setFromPoints(points);
                const lineMat = new THREE.LineBasicMaterial({
                    color: 0x9d4edd, // Purple line
                    transparent: true,
                    opacity: 0.6,
                    linewidth: 1
                });
                const connectionLine = new THREE.Line(lineGeom, lineMat);
                branchGroup.add(connectionLine);

                // Save reference for animation (e.g. pulsing)
                particles.push({ sphere, localX, localY, localZ, baseRadius: radius, phase: Math.random() * Math.PI });
            }
            blockGroup.userData.particles = particles;

            this.scene.add(blockGroup);
            this.cubes.push(blockGroup);

            // Add lines connecting the blocks
            if (idx > 0) {
                const prevCube = this.cubes[idx - 1];
                const points = [
                    new THREE.Vector3(prevCube.position.x, prevCube.position.y, prevCube.position.z),
                    new THREE.Vector3(x, y, z)
                ];
                const lineGeom = new THREE.BufferGeometry().setFromPoints(points);
                const lineMat = new THREE.LineBasicMaterial({
                    color: 0x9d4edd,
                    linewidth: 1.5,
                    transparent: true,
                    opacity: 0.7
                });
                const line = new THREE.Line(lineGeom, lineMat);
                this.scene.add(line);
                this.lines.push(line);
            }
        });
    }

    createConstellation() {
        const nodeCount = 80;
        this.nodes = [];
        
        // Generate random nodes
        for (let i = 0; i < nodeCount; i++) {
            this.nodes.push({
                position: new THREE.Vector3(
                    (Math.random() - 0.5) * 35,
                    (Math.random() - 0.5) * 20,
                    (Math.random() - 0.5) * 20 - 5
                ),
                velocity: new THREE.Vector3(
                    (Math.random() - 0.5) * 0.015,
                    (Math.random() - 0.5) * 0.015,
                    (Math.random() - 0.5) * 0.015
                )
            });
        }

        // 1. Points geometry for rendering the node spheres
        const pointGeom = new THREE.BufferGeometry();
        const positions = new Float32Array(nodeCount * 3);
        this.nodes.forEach((node, idx) => {
            positions[idx * 3] = node.position.x;
            positions[idx * 3 + 1] = node.position.y;
            positions[idx * 3 + 2] = node.position.z;
        });
        pointGeom.setAttribute('position', new THREE.BufferAttribute(positions, 3));
        
        const pointMat = new THREE.PointsMaterial({
            color: 0x00f2fe,
            size: 0.15,
            transparent: true,
            opacity: 0.5
        });
        this.nodePoints = new THREE.Points(pointGeom, pointMat);
        this.scene.add(this.nodePoints);

        // 2. LineSegments for the connections (spiderweb)
        const maxLines = 300;
        const lineGeom = new THREE.BufferGeometry();
        this.linePositions = new Float32Array(maxLines * 2 * 3); // 2 points per line, 3 coords per point
        lineGeom.setAttribute('position', new THREE.BufferAttribute(this.linePositions, 3));
        
        const lineMat = new THREE.LineBasicMaterial({
            color: 0x00f2fe,
            transparent: true,
            opacity: 0.12,
            linewidth: 1
        });
        this.connections = new THREE.LineSegments(lineGeom, lineMat);
        this.scene.add(this.connections);
    }

    setupEventListeners() {
        window.addEventListener('resize', this.onWindowResize.bind(this));

        // Use container for mouse move, but window for raycasting if required
        this.container.addEventListener('mousemove', this.onMouseMove.bind(this));
        this.container.addEventListener('click', this.onClick.bind(this));

        // Create a floating tooltip element safely
        this.tooltip = document.createElement('div');
        this.tooltip.style.position = 'absolute';
        this.tooltip.style.padding = '6px 12px';
        this.tooltip.style.background = 'rgba(7, 11, 25, 0.9)';
        this.tooltip.style.border = '1px solid #00f2fe';
        this.tooltip.style.borderRadius = '6px';
        this.tooltip.style.color = '#ffffff';
        this.tooltip.style.fontFamily = 'Space Grotesk, sans-serif';
        this.tooltip.style.fontSize = '12px';
        this.tooltip.style.pointerEvents = 'none';
        this.tooltip.style.display = 'none';
        this.tooltip.style.zIndex = '100';
        this.container.appendChild(this.tooltip);
    }

    onMouseMove(event) {
        const rect = this.container.getBoundingClientRect();
        this.mouse.x = ((event.clientX - rect.left) / rect.width) * 2 - 1;
        this.mouse.y = -((event.clientY - rect.top) / rect.height) * 2 + 1;

        // Position tooltip
        this.tooltip.style.left = `${event.clientX - rect.left + 15}px`;
        this.tooltip.style.top = `${event.clientY - rect.top + 15}px`;
    }

    onClick(event) {
        this.raycaster.setFromCamera(this.mouse, this.camera);
        const intersects = this.raycaster.intersectObjects(this.scene.children, true);

        if (intersects.length > 0) {
            // Find root group in intersects hierarchy
            let rootGroup = intersects[0].object;
            while (rootGroup.parent && rootGroup.parent !== this.scene) {
                rootGroup = rootGroup.parent;
            }

            if (rootGroup.userData && rootGroup.userData.blockHeight) {
                window.location.href = `index.php?block=${rootGroup.userData.blockHeight}`;
            }
        }
    }

    onWindowResize() {
        const width = this.container.clientWidth;
        const height = this.container.clientHeight;

        this.camera.aspect = width / height;
        this.camera.updateProjectionMatrix();

        this.renderer.setSize(width, height);
    }

    animate() {
        requestAnimationFrame(this.animate.bind(this));

        // Rotate individual cubes slightly
        this.cubes.forEach((cube) => {
            cube.rotation.x += 0.005;
            cube.rotation.y += 0.008;

            // Rotate the branching group in the opposite direction
            if (cube.userData.branchGroup) {
                cube.userData.branchGroup.rotation.y -= 0.01;
            }

            // Gently pulse the transaction spheres (scale animation)
            if (cube.userData.particles) {
                cube.userData.particles.forEach((p) => {
                    p.phase += 0.04;
                    const scalePulse = 1.0 + Math.sin(p.phase) * 0.15;
                    p.sphere.scale.set(scalePulse, scalePulse, scalePulse);
                });
            }
        });

        // Update constellation nodes & spiderweb connections
        if (this.nodes) {
            const positions = this.nodePoints.geometry.attributes.position.array;
            
            // Update node positions
            this.nodes.forEach((node, idx) => {
                node.position.add(node.velocity);
                
                // Boundary check (wrap around/bounce)
                if (Math.abs(node.position.x) > 18) node.velocity.x *= -1;
                if (Math.abs(node.position.y) > 10) node.velocity.y *= -1;
                if (Math.abs(node.position.z + 5) > 10) node.velocity.z *= -1;

                positions[idx * 3] = node.position.x;
                positions[idx * 3 + 1] = node.position.y;
                positions[idx * 3 + 2] = node.position.z;
            });
            this.nodePoints.geometry.attributes.position.needsUpdate = true;

            // Build spiderweb connections dynamically based on distance
            let lineIdx = 0;
            const lineArray = this.connections.geometry.attributes.position.array;
            const maxDist = 4.2;

            for (let i = 0; i < this.nodes.length; i++) {
                for (let j = i + 1; j < this.nodes.length; j++) {
                    const dist = this.nodes[i].position.distanceTo(this.nodes[j].position);
                    if (dist < maxDist && lineIdx < lineArray.length - 6) {
                        lineArray[lineIdx++] = this.nodes[i].position.x;
                        lineArray[lineIdx++] = this.nodes[i].position.y;
                        lineArray[lineIdx++] = this.nodes[i].position.z;
                        
                        lineArray[lineIdx++] = this.nodes[j].position.x;
                        lineArray[lineIdx++] = this.nodes[j].position.y;
                        lineArray[lineIdx++] = this.nodes[j].position.z;
                    }
                }
            }
            
            // Clear the rest of the buffer
            while (lineIdx < lineArray.length) {
                lineArray[lineIdx++] = 0;
            }
            this.connections.geometry.attributes.position.needsUpdate = true;
        }

        // Raycasting for hover highlights
        this.raycaster.setFromCamera(this.mouse, this.camera);
        const intersects = this.raycaster.intersectObjects(this.scene.children, true);

        if (intersects.length > 0) {
            let rootGroup = intersects[0].object;
            while (rootGroup.parent && rootGroup.parent !== this.scene) {
                rootGroup = rootGroup.parent;
            }

            if (rootGroup.userData && rootGroup.userData.blockHeight) {
                if (this.hoveredCube !== rootGroup) {
                    this.resetHover();
                    this.hoveredCube = rootGroup;

                    // Neon Highlight colors on hover (change color to Violet/Pink)
                    rootGroup.userData.innerCube.material.color.setHex(0xff007f);
                    rootGroup.userData.outerWireframe.material.color.setHex(0xff007f);
                    this.container.style.cursor = 'pointer';

                    // Update and show tooltip securely
                    this.tooltip.textContent = `Blok : #${rootGroup.userData.blockHeight} (${rootGroup.userData.txCount} Transaksi)`;
                    this.tooltip.style.display = 'block';
                }
            }
        } else {
            this.resetHover();
        }

        // Smooth camera parallax based on mouse
        this.camera.position.x += (this.mouse.x * 2 - this.camera.position.x) * 0.05;
        this.camera.position.y += (this.mouse.y * 2 - this.camera.position.y) * 0.05;
        this.camera.lookAt(0, 0, 0);

        this.renderer.render(this.scene, this.camera);
    }

    resetHover() {
        if (this.hoveredCube) {
            const origColor = this.hoveredCube.userData.originalColor;
            this.hoveredCube.userData.innerCube.material.color.setHex(origColor);
            this.hoveredCube.userData.outerWireframe.material.color.setHex(origColor);
            this.hoveredCube.style = '';
            this.hoveredCube = null;
            this.container.style.cursor = 'default';
            this.tooltip.style.display = 'none';
        }
    }
}

// Instantiate on load
document.addEventListener('DOMContentLoaded', () => {
    new BlockchainVisualizer('threejs-canvas-container');
});
